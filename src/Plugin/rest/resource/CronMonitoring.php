<?php

// phpcs:ignore PHPCompatibility.Keywords.ForbiddenNamesAsDeclared.resourceFound
namespace Drupal\logs_monitoring\Plugin\rest\resource;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\logs_monitoring\LogsMonitoringInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a resource that indicates whether cron still runs to completion.
 *
 * Core's Cron::run() calls invokeCronHandlers(), then processQueues(), and only
 * then setCronLastTime(), so a cron run killed part way through - fatal error,
 * PHP timeout, OOM, killed worker - never advances the timestamp. Comparing it
 * against a threshold therefore detects both "cron was never triggered" and
 * "cron is triggered but dies".
 *
 * It does not detect a queue worker that throws on every item: core catches
 * \Exception in Cron::processQueue(), logs it and leaves the item queued, so
 * cron still reaches setCronLastTime() and this check still reports "ok". Point
 * a log config at the Drupal error log to cover that case.
 *
 * On a site running Ultimate Cron the timestamp is even weaker, because every
 * job runs independently and per-job failures are caught by design. Enable the
 * logs_monitoring_ultimate_cron submodule and this check also inspects each
 * job, reporting "degraded" when cron is firing but a job is broken.
 *
 * @RestResource(
 *   id = "logs_monitoring_cron",
 *   label = @Translation("Cron monitoring"),
 *   uri_paths = {
 *     "canonical" = "/admin/reports/monitoring/cron"
 *   }
 * )
 */
class CronMonitoring extends StalenessResourceBase {

  /**
   * The state storage.
   *
   * @var \Drupal\Core\State\StateInterface
   */
  protected $state;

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
    StateInterface $state,
    ModuleHandlerInterface $module_handler,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $serializer_formats, $logger, $config_factory, $time, $module_handler);
    $this->state = $state;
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
      $container->get('datetime.time'),
      $container->get('state'),
      $container->get('module_handler')
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function getCheckName(): string {
    return 'cron';
  }

  /**
   * {@inheritdoc}
   */
  protected function getLastRun(): ?int {
    $last = (int) $this->state->get(LogsMonitoringInterface::STATE_CRON_LAST, 0);

    return $last > 0 ? $last : NULL;
  }

}
