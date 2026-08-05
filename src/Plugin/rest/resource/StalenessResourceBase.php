<?php

// phpcs:ignore PHPCompatibility.Keywords.ForbiddenNamesAsDeclared.resourceFound
namespace Drupal\logs_monitoring\Plugin\rest\resource;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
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
   * The module handler.
   *
   * @var \Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * Problems reported by other modules, resolved once per request.
   *
   * @var array|null
   */
  protected $problems;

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
    ModuleHandlerInterface $module_handler,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $serializer_formats, $logger);
    $this->configFactory = $config_factory;
    $this->time = $time;
    $this->moduleHandler = $module_handler;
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
   * Returns reasons this check is unhealthy beyond its own staleness.
   *
   * A fresh timestamp only proves the thing ran recently, not that the work it
   * was supposed to do succeeded. Anything that can tell the difference reports
   * it through hook_logs_monitoring_problems(), and the check goes 503 with
   * status "degraded" even when the timestamp is current.
   *
   * @return array
   *   A list of problems. Empty when there is nothing beyond staleness to
   *   report.
   *
   * @see hook_logs_monitoring_problems()
   */
  protected function getProblems(): array {
    if ($this->problems === NULL) {
      $this->problems = $this->moduleHandler
        ->invokeAll('logs_monitoring_problems', [$this->getCheckName()]);
    }

    return $this->problems;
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
    $fresh = $age !== NULL && $age < $threshold;
    $problems = $this->getProblems();

    if ($age === NULL) {
      $status = LogsMonitoringInterface::STATUS_NEVER;
    }
    elseif (!$fresh) {
      $status = LogsMonitoringInterface::STATUS_STALE;
    }
    elseif ($problems) {
      // It ran recently, but part of what it was supposed to do is broken.
      $status = LogsMonitoringInterface::STATUS_DEGRADED;
    }
    else {
      $status = LogsMonitoringInterface::STATUS_OK;
    }

    $healthy = $fresh && !$problems;

    $data = $this->alterResponseData([
      'check' => $this->getCheckName(),
      'status' => $status,
      'last_run' => (int) $last,
      'age_seconds' => $age,
      'threshold' => $threshold,
    ]);

    // ModuleHandlerInterface::alter() takes its context arguments by reference,
    // so this cannot be the return value of a method call.
    $check = $this->getCheckName();
    $this->moduleHandler->alter('logs_monitoring_response', $data, $check);

    $response = new JsonResponse($data, $healthy ? 200 : 503);

    // A health check that is served from a CDN or reverse proxy is worthless,
    // so make sure nothing in front of Drupal keeps a copy.
    $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

    return $response;
  }

}
