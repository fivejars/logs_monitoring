<?php

namespace Drupal\Tests\logs_monitoring\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\logs_monitoring\LogsMonitoringInterface;

/**
 * Tests the cron monitoring endpoint's staleness verdict.
 *
 * @group logs_monitoring
 */
class CronMonitoringTest extends KernelTestBase {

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
    $this->installConfig(['logs_monitoring']);
  }

  /**
   * Returns the resource plugin under test.
   */
  protected function resource() {
    return $this->container->get('plugin.manager.rest')
      ->createInstance('logs_monitoring_cron');
  }

  /**
   * Sets how long ago cron last completed.
   *
   * @param int|null $seconds_ago
   *   Seconds in the past, or NULL to record no cron run at all.
   */
  protected function setCronAge(?int $seconds_ago): void {
    $state = $this->container->get('state');
    if ($seconds_ago === NULL) {
      $state->delete(LogsMonitoringInterface::STATE_CRON_LAST);
      return;
    }
    $now = $this->container->get('datetime.time')->getRequestTime();
    $state->set(LogsMonitoringInterface::STATE_CRON_LAST, $now - $seconds_ago);
  }

  /**
   * Tests a cron run inside the threshold.
   */
  public function testHealthy(): void {
    $this->setCronAge(60);

    $response = $this->resource()->get();
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame('cron', $data['check']);
    $this->assertSame(LogsMonitoringInterface::STATUS_OK, $data['status']);
    $this->assertSame(60, $data['age_seconds']);
    $this->assertSame(3600, $data['threshold']);
  }

  /**
   * Tests a cron run older than the threshold.
   */
  public function testStale(): void {
    $this->setCronAge(7200);

    $response = $this->resource()->get();
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame(LogsMonitoringInterface::STATUS_STALE, $data['status']);
    $this->assertSame(7200, $data['age_seconds']);
  }

  /**
   * Tests a site where cron has never completed.
   */
  public function testNever(): void {
    $this->setCronAge(NULL);

    $response = $this->resource()->get();
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame(LogsMonitoringInterface::STATUS_NEVER, $data['status']);
    $this->assertNull($data['age_seconds']);
    $this->assertSame(0, $data['last_run']);
  }

  /**
   * Tests that the threshold is read from configuration.
   */
  public function testConfiguredThreshold(): void {
    $this->config(LogsMonitoringInterface::CONFIG_NAME)
      ->set('cron.max_age', 120)
      ->save();
    $this->setCronAge(300);

    $response = $this->resource()->get();
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame(120, $data['threshold']);
  }

  /**
   * Tests the fallback when no threshold is configured.
   *
   * A site that has never visited the settings form must not end up with a
   * threshold of 0, which would report every cron run as stale.
   */
  public function testUnsetThresholdFallsBackToDefault(): void {
    $this->config(LogsMonitoringInterface::CONFIG_NAME)
      ->clear('cron.max_age')
      ->save();
    $this->setCronAge(60);

    $response = $this->resource()->get();
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(LogsMonitoringInterface::DEFAULT_MAX_AGE, $data['threshold']);
  }

  /**
   * Tests that nothing job-related is reported without the submodule.
   *
   * The per-job inspection is additive and lives in
   * logs_monitoring_ultimate_cron. Without it the response keeps exactly the
   * shape an existing monitor already expects.
   */
  public function testNoJobKeysWithoutTheSubmodule(): void {
    $this->assertFalse(
      $this->container->get('module_handler')->moduleExists('logs_monitoring_ultimate_cron')
    );

    $this->setCronAge(60);
    $response = $this->resource()->get();
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(LogsMonitoringInterface::STATUS_OK, $data['status']);
    $this->assertArrayNotHasKey('jobs_checked', $data);
    $this->assertArrayNotHasKey('failing_jobs', $data);
  }

  /**
   * Tests that the response forbids caching.
   *
   * A health check served from a proxy would keep reporting the last good
   * status, which is worse than having no check at all.
   */
  public function testResponseIsNotCacheable(): void {
    $this->setCronAge(60);

    $cache_control = $this->resource()->get()->headers->get('Cache-Control');

    $this->assertStringContainsString('no-store', $cache_control);
  }

}
