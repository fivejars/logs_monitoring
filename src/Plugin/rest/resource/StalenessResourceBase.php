<?php

// phpcs:ignore PHPCompatibility.Keywords.ForbiddenNamesAsDeclared.resourceFound
namespace Drupal\logs_monitoring\Plugin\rest\resource;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\logs_monitoring\LogsMonitoringInterface;
use Drupal\rest\Plugin\ResourceBase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Base class for resources that report how long ago something last succeeded.
 *
 * Both the cron and the Drush check answer the same question - "did this
 * complete recently enough?" - and only differ in where the timestamp comes
 * from. Keeping the response shape in one place is what lets an uptime monitor
 * treat the endpoints interchangeably.
 *
 * Subclasses supply the timestamp; this class owns the arithmetic, the status
 * vocabulary and the HTTP semantics.
 */
abstract class StalenessResourceBase extends ResourceBase {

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
   * Returns the name of this check.
   *
   * Used as the "check" value in the response and as the configuration group
   * holding this check's threshold, so "cron" reads cron.max_age.
   *
   * @return string
   *   A short machine name, for example "cron".
   */
  abstract protected function getCheckName(): string;

  /**
   * Returns the time this check last completed.
   *
   * @return int|null
   *   A Unix timestamp, or NULL when the check has never completed.
   */
  abstract protected function getLastRun(): ?int;

  /**
   * Lets a subclass add to the response body.
   *
   * @param array $data
   *   The response data assembled by this class.
   *
   * @return array
   *   The response data to serialise.
   */
  protected function alterResponseData(array $data): array {
    return $data;
  }

  /**
   * Responds to GET requests.
   *
   * Reports how long ago the check last completed and returns 503 once that
   * exceeds the configured threshold, so an uptime monitor can alert on it.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The response describing the check's health.
   */
  public function get(): JsonResponse {
    $threshold = (int) $this->configFactory
      ->get(LogsMonitoringInterface::CONFIG_NAME)
      ->get($this->getCheckName() . '.max_age')
      ?: LogsMonitoringInterface::DEFAULT_MAX_AGE;

    $last = $this->getLastRun();

    // A missing timestamp means the check has never completed on this site, in
    // which case there is no meaningful age to report.
    $age = $last > 0 ? $this->time->getRequestTime() - $last : NULL;
    $healthy = $age !== NULL && $age < $threshold;

    if ($age === NULL) {
      $status = LogsMonitoringInterface::STATUS_NEVER;
    }
    else {
      $status = $healthy ? LogsMonitoringInterface::STATUS_OK : LogsMonitoringInterface::STATUS_STALE;
    }

    $data = $this->alterResponseData([
      'check' => $this->getCheckName(),
      'status' => $status,
      'last_run' => (int) $last,
      'age_seconds' => $age,
      'threshold' => $threshold,
    ]);

    $response = new JsonResponse($data, $healthy ? 200 : 503);

    // A health check that is served from a CDN or reverse proxy is worthless,
    // so make sure nothing in front of Drupal keeps a copy.
    $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

    return $response;
  }

}
