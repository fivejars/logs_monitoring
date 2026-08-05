<?php

// phpcs:ignore PHPCompatibility.Keywords.ForbiddenNamesAsDeclared.resourceFound
namespace Drupal\logs_monitoring\Plugin\rest\resource;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\logs_monitoring\Heartbeat;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a resource that indicates whether Drush still works from the CLI.
 *
 * A web request cannot test Drush itself: shelling out from the web server
 * would run under the wrong PHP SAPI, the wrong user and the wrong
 * environment, which is precisely where CLI-only breakage hides. So the check
 * is inverted. The "logs-monitoring:heartbeat" Drush command, run from the
 * system crontab, performs the checks and records a timestamp; this endpoint
 * only reports how old that timestamp is.
 *
 * That makes the heartbeat a dead man's switch. Anything that stops scheduled
 * Drush from completing - a broken vendor directory, a CLI PHP upgrade, a
 * settings.php the cron user cannot read, database credentials that only work
 * over the web server's socket, a removed crontab entry - leaves the timestamp
 * behind and this endpoint starts answering 503.
 *
 * @RestResource(
 *   id = "logs_monitoring_drush",
 *   label = @Translation("Drush monitoring"),
 *   uri_paths = {
 *     "canonical" = "/admin/reports/drush-monitoring"
 *   }
 * )
 */
class DrushMonitoring extends StalenessResourceBase {

  /**
   * The heartbeat storage.
   *
   * @var \Drupal\logs_monitoring\Heartbeat
   */
  protected $heartbeat;

  /**
   * The current user.
   *
   * @var \Drupal\Core\Session\AccountInterface
   */
  protected $currentUser;

  /**
   * The heartbeat payload, read once per request.
   *
   * @var array|null
   */
  protected $payload;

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
    Heartbeat $heartbeat,
    AccountInterface $current_user,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $serializer_formats, $logger, $config_factory, $time, $module_handler);
    $this->heartbeat = $heartbeat;
    $this->currentUser = $current_user;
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
      $container->get('module_handler'),
      $container->get('logs_monitoring.heartbeat'),
      $container->get('current_user')
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function getCheckName(): string {
    return 'drush';
  }

  /**
   * {@inheritdoc}
   */
  protected function getLastRun(): ?int {
    $this->payload = $this->heartbeat->read();

    return $this->payload['ts'] ?? NULL;
  }

  /**
   * {@inheritdoc}
   */
  protected function alterResponseData(array $data): array {
    // The recorded diagnostics name the CLI PHP version, the host and the
    // system user, which is exactly what is needed to debug a stale heartbeat
    // and exactly what should not be handed to anonymous traffic. Uptime
    // monitors only need the status code, so keep the detail for operators.
    if ($this->payload && $this->currentUser->hasPermission('administer site configuration')) {
      $meta = $this->payload;
      unset($meta['ts']);
      $data['meta'] = $meta;
    }

    return $data;
  }

}
