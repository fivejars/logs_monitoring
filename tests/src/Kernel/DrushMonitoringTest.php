<?php

namespace Drupal\Tests\logs_monitoring\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\logs_monitoring\LogsMonitoringInterface;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

/**
 * Tests the Drush monitoring endpoint's staleness verdict and meta gating.
 *
 * @group logs_monitoring
 */
class DrushMonitoringTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'serialization',
    'rest',
    'logs_monitoring',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['logs_monitoring', 'user']);
  }

  /**
   * Returns the resource plugin under test.
   */
  protected function resource() {
    return $this->container->get('plugin.manager.rest')
      ->createInstance('logs_monitoring_drush');
  }

  /**
   * Records a heartbeat the given number of seconds in the past.
   */
  protected function recordHeartbeat(int $seconds_ago, array $meta = []): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $this->container->get('state')->set(LogsMonitoringInterface::STATE_DRUSH_LAST, [
      'ts' => $now - $seconds_ago,
      'iso' => gmdate('c', $now - $seconds_ago),
    ] + $meta);
  }

  /**
   * Tests a heartbeat inside the threshold.
   */
  public function testHealthy(): void {
    $this->recordHeartbeat(60);

    $response = $this->resource()->get();
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame('drush', $data['check']);
    $this->assertSame(LogsMonitoringInterface::STATUS_OK, $data['status']);
    $this->assertSame(60, $data['age_seconds']);
  }

  /**
   * Tests a heartbeat older than the threshold.
   */
  public function testStale(): void {
    $this->recordHeartbeat(7200);

    $response = $this->resource()->get();
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame(LogsMonitoringInterface::STATUS_STALE, $data['status']);
  }

  /**
   * Tests a site where the heartbeat has never been recorded.
   */
  public function testNever(): void {
    $response = $this->resource()->get();
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame(LogsMonitoringInterface::STATUS_NEVER, $data['status']);
    $this->assertNull($data['age_seconds']);
    $this->assertArrayNotHasKey('meta', $data);
  }

  /**
   * Tests that a bare integer heartbeat is understood.
   *
   * The README documents "drush state:set ... --input-format=integer" as the
   * way to simulate a stale heartbeat, so that shape has to keep working.
   */
  public function testBareIntegerHeartbeat(): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $this->container->get('state')
      ->set(LogsMonitoringInterface::STATE_DRUSH_LAST, $now - 30);

    $response = $this->resource()->get();
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(30, $data['age_seconds']);
  }

  /**
   * Tests that diagnostics are withheld from users without the permission.
   *
   * The meta names the host, the system user and the CLI PHP build. An
   * anonymous uptime monitor only needs the status code.
   */
  public function testMetaHiddenFromAnonymous(): void {
    $this->recordHeartbeat(60, ['hostname' => 'web-01', 'os_user' => 'www-data']);

    $data = json_decode($this->resource()->get()->getContent(), TRUE);

    $this->assertArrayNotHasKey('meta', $data);
  }

  /**
   * Tests that diagnostics are exposed to users who may see site reports.
   */
  public function testMetaVisibleToReportViewer(): void {
    $this->recordHeartbeat(60, ['hostname' => 'web-01', 'os_user' => 'www-data']);

    $role = Role::create(['id' => 'reporter', 'label' => 'Reporter']);
    $role->grantPermission('administer site configuration');
    $role->save();

    // User 1 would bypass permissions entirely, so burn that ID first.
    User::create(['name' => 'root'])->save();
    $account = User::create(['name' => 'reporter', 'roles' => ['reporter']]);
    $account->save();
    $this->container->get('account_switcher')->switchTo($account);

    $data = json_decode($this->resource()->get()->getContent(), TRUE);

    $this->assertSame('web-01', $data['meta']['hostname']);
    $this->assertSame('www-data', $data['meta']['os_user']);
    // The timestamp is already reported as last_run; no need to repeat it.
    $this->assertArrayNotHasKey('ts', $data['meta']);
  }

}
