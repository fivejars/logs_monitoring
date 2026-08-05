<?php

// phpcs:ignore PHPCompatibility.Keywords.ForbiddenNamesAsDeclared.resourceFound
namespace Drupal\logs_monitoring\Plugin\rest\resource;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\logs_monitoring\LogsMonitoringInterface;
use Drupal\logs_monitoring\Utils\FileReader;
use Drupal\rest\Plugin\ResourceBase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Provides a resource that indicate about errors in the logs.
 *
 * A log is unhealthy when it contains one of the configured error words, when
 * it cannot be read at all, or when it has not been written to within its
 * configured max age. That last case is what catches a process dying silently:
 * a scheduled job that stops running writes nothing, so searching for error
 * text would find nothing and report healthy forever.
 *
 * @RestResource(
 *   id = "logs_monitoring",
 *   label = @Translation("Logs monitoring"),
 *   uri_paths = {
 *     "canonical" = "/admin/reports/monitoring/logs"
 *   }
 * )
 */
class LogsMonitoring extends ResourceBase {

  /**
   * Status reported when a log is healthy.
   */
  const STATUS_OK = 'OK';

  /**
   * Status reported when a log contains one of the configured error words.
   */
  const STATUS_ERROR = 'NOK';

  /**
   * Status reported when the configured path does not exist.
   */
  const STATUS_NOT_FOUND = 'Not found.';

  /**
   * Status reported when the path exists but cannot be read.
   */
  const STATUS_UNREADABLE = 'Unreadable.';

  /**
   * Status reported when a log has not been written to recently enough.
   */
  const STATUS_STALE = 'Stale.';

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected $time;

  /**
   * {@inheritdoc}
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    array $serializer_formats,
    LoggerInterface $logger,
    ConfigFactoryInterface $config_factory,
    TimeInterface $time,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $serializer_formats, $logger);
    $this->configFactory = $config_factory;
    $this->time = $time;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->getParameter('serializer.formats'),
      $container->get('logger.factory')->get('rest'),
      $container->get('config.factory'),
      $container->get('datetime.time')
    );
  }

  /**
   * Responds to GET requests.
   *
   * Reports the status of every configured log and returns 503 when any of them
   * is unhealthy, so an uptime monitor can alert on it.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The response containing the requested variety data.
   */
  public function get(): JsonResponse {
    $log_configs = $this->configFactory
      ->get(LogsMonitoringInterface::CONFIG_NAME)
      ->get('log_configs') ?? [];

    $result = [];
    $has_failure = FALSE;

    foreach ($log_configs as $log_config) {
      $path = trim($log_config['path_to_logs'] ?? '');
      if ($path === '') {
        continue;
      }

      $report = $this->checkLog($path, $log_config);

      // Two configured paths can share a basename, in which case the second
      // would otherwise overwrite the first and quietly vanish from the report.
      $key = basename($path);
      if (isset($result[$key])) {
        $key = $path;
      }
      $result[$key] = $report;

      // Never lower the verdict. Deciding the status code inside the loop is
      // how a later healthy - or missing - log used to erase an error found in
      // an earlier one.
      $has_failure = $has_failure || $report['status'] !== self::STATUS_OK;
    }

    $response = new JsonResponse($result, $has_failure ? 503 : 200);

    // A health check that is served from a CDN or reverse proxy is worthless,
    // so make sure nothing in front of Drupal keeps a copy.
    $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

    return $response;
  }

  /**
   * Determines the status of a single configured log.
   *
   * @param string $path
   *   Absolute path to the log file.
   * @param array $log_config
   *   The log's configuration.
   *
   * @return array
   *   A report with at least a "status" key.
   */
  protected function checkLog(string $path, array $log_config): array {
    // An unreadable log is a failure in its own right. A rotated, renamed or
    // permission-denied log cannot be searched, and treating that as healthy is
    // how a monitor goes green while nobody is watching anything.
    if (!file_exists($path)) {
      return ['status' => self::STATUS_NOT_FOUND];
    }
    if (!is_readable($path)) {
      return ['status' => self::STATUS_UNREADABLE];
    }

    $modified = filemtime($path);
    if ($modified === FALSE) {
      return ['status' => self::STATUS_UNREADABLE];
    }

    $report = [
      'status' => self::STATUS_OK,
      'last_modified' => date('Y-m-d H:i:s', $modified),
    ];

    $tail = FileReader::tailCustom($path, (int) ($log_config['lines_count'] ?? 0));
    if ($tail === FALSE) {
      $report['status'] = self::STATUS_UNREADABLE;
      return $report;
    }

    // An unset or zero max age means the log config predates this check or was
    // saved without one; fall back to the default rather than skipping it.
    $max_age = (int) ($log_config['max_age'] ?? 0)
      ?: LogsMonitoringInterface::DEFAULT_MAX_AGE;
    $report['age_seconds'] = $this->time->getRequestTime() - $modified;

    // An error in the log is more actionable than the log being quiet, so it
    // wins when both are true.
    if ($this->isErrorFound($tail, $log_config)) {
      $report['status'] = self::STATUS_ERROR;
    }
    elseif ($report['age_seconds'] > $max_age) {
      $report['status'] = self::STATUS_STALE;
    }

    return $report;
  }

  /**
   * Check if error is found in the log file contents.
   *
   * @param string $tail
   *   The end of the log file, as returned by the file reader.
   * @param array $log_config
   *   The log's configuration, holding the search and exclude words.
   *
   * @return bool
   *   Indicate if error found.
   */
  protected function isErrorFound(string $tail, array $log_config): bool {
    $words = $this->parseWords($log_config['search_words'] ?? '');
    if (!$words) {
      return FALSE;
    }

    $exclude_words = $this->parseWords($log_config['exclude_words'] ?? '');
    if ($exclude_words) {
      $filtered_lines = [];
      foreach (preg_split('/\R/', $tail) as $line) {
        $exclude_line = FALSE;
        foreach ($exclude_words as $exclude_word) {
          if (mb_stripos($line, $exclude_word) !== FALSE) {
            $exclude_line = TRUE;
            break;
          }
        }
        if (!$exclude_line) {
          $filtered_lines[] = $line;
        }
      }
      $tail = implode(PHP_EOL, $filtered_lines);
    }

    foreach ($words as $word) {
      if (mb_stripos($tail, $word) !== FALSE) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Splits a configured multi-line word list into trimmed, non-empty words.
   *
   * Handles every line ending, since the value comes from a browser textarea
   * and is not necessarily written with the server's PHP_EOL.
   *
   * @param string $value
   *   The raw configuration value.
   *
   * @return array
   *   The words to match.
   */
  protected function parseWords(string $value): array {
    if (trim($value) === '') {
      return [];
    }

    $words = array_map('trim', preg_split('/\R/', $value));

    return array_values(array_filter($words, static fn ($word) => $word !== ''));
  }

}
