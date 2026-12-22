<?php

namespace Drupal\Tests\logs_monitoring\Functional;

use Drupal\logs_monitoring\LogsMonitoringInterface;
use Drupal\Tests\BrowserTestBase;

/**
 * Tests the monitoring endpoints over HTTP, as an uptime monitor sees them.
 *
 * The kernel tests cover the verdict. This covers everything between the plugin
 * and the monitor: that the routes exist, that an anonymous request is allowed,
 * that no cache layer serves a stale verdict, and that the diagnostics are not
 * handed to the public.
 *
 * @group logs_monitoring
 */
class MonitoringEndpointsTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'serialization',
    'rest',
    'page_cache',
    'dynamic_page_cache',
    // Local tasks are rendered by a block, so asserting on the tabs needs one
    // placed. A bare install places none.
    'block',
    'logs_monitoring',
  ];

  /**
   * The cron monitoring path.
   */
  const CRON_PATH = '/admin/reports/monitoring/cron';

  /**
   * The Drush monitoring path.
   */
  const DRUSH_PATH = '/admin/reports/monitoring/drush';

  /**
   * The logs monitoring path.
   */
  const LOGS_PATH = '/admin/reports/monitoring/logs';

  /**
   * The superseded logs monitoring path, retained for existing monitors.
   */
  const LOGS_LEGACY_PATH = '/admin/reports/logs-monitoring';

  /**
   * The admin overview page.
   */
  const OVERVIEW_PATH = '/admin/reports/monitoring';

  /**
   * Sets a state key to a timestamp the given number of seconds in the past.
   */
  protected function setAge(string $key, int $seconds_ago): void {
    $this->container->get('state')
      ->set($key, \Drupal::time()->getRequestTime() - $seconds_ago);
  }

  /**
   * Tests that anonymous requests are allowed and report a healthy cron.
   *
   * Anonymous access is the whole point: an uptime monitor does not
   * authenticate. If hook_install failed to grant the permission this returns
   * 403, which a monitor would report as an outage forever.
   */
  public function testAnonymousAccess(): void {
    $this->setAge(LogsMonitoringInterface::STATE_CRON_LAST, 60);

    $this->drupalGet(self::CRON_PATH);
    $this->assertSession()->statusCodeEquals(200);

    $data = json_decode($this->getSession()->getPage()->getContent(), TRUE);
    $this->assertSame('cron', $data['check']);
    $this->assertSame(LogsMonitoringInterface::STATUS_OK, $data['status']);
  }

  /**
   * Tests that the endpoint works without an explicit format on the query.
   *
   * A single-format REST resource makes json the default request format, so the
   * monitor URL needs no "?_format=json". Both spellings have to keep working,
   * because that is what is already configured in Uptimerobot.
   */
  public function testWorksWithAndWithoutFormatQuery(): void {
    $this->setAge(LogsMonitoringInterface::STATE_CRON_LAST, 60);

    $this->drupalGet(self::CRON_PATH);
    $this->assertSession()->statusCodeEquals(200);

    $this->drupalGet(self::CRON_PATH, ['query' => ['_format' => 'json']]);
    $this->assertSession()->statusCodeEquals(200);
  }

  /**
   * Tests that a stale check answers 503 over HTTP.
   */
  public function testStaleReturns503(): void {
    $this->setAge(LogsMonitoringInterface::STATE_CRON_LAST, 7200);

    $this->drupalGet(self::CRON_PATH);
    $this->assertSession()->statusCodeEquals(503);
  }

  /**
   * Tests that a never-run check answers 503 over HTTP.
   */
  public function testNeverReturns503(): void {
    $this->container->get('state')
      ->delete(LogsMonitoringInterface::STATE_CRON_LAST);

    $this->drupalGet(self::CRON_PATH);
    $this->assertSession()->statusCodeEquals(503);

    $this->drupalGet(self::DRUSH_PATH);
    $this->assertSession()->statusCodeEquals(503);
  }

  /**
   * Tests that the verdict is never served from a cache.
   *
   * This is the one that matters most. With the anonymous page cache enabled, a
   * cached 200 would keep reporting healthy after the site broke, which is
   * worse than having no monitoring at all: it actively reassures.
   */
  public function testVerdictIsNotCached(): void {
    $this->setAge(LogsMonitoringInterface::STATE_CRON_LAST, 60);

    $this->drupalGet(self::CRON_PATH);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseHeaderContains('Cache-Control', 'no-store');

    // Same URL, same anonymous session, only the underlying state changed.
    $this->setAge(LogsMonitoringInterface::STATE_CRON_LAST, 7200);

    $this->drupalGet(self::CRON_PATH);
    $this->assertSession()->statusCodeEquals(503);
  }

  /**
   * Tests the same for the Drush endpoint.
   */
  public function testDrushVerdictIsNotCached(): void {
    $this->setAge(LogsMonitoringInterface::STATE_DRUSH_LAST, 60);

    $this->drupalGet(self::DRUSH_PATH);
    $this->assertSession()->statusCodeEquals(200);

    $this->setAge(LogsMonitoringInterface::STATE_DRUSH_LAST, 7200);

    $this->drupalGet(self::DRUSH_PATH);
    $this->assertSession()->statusCodeEquals(503);
  }

  /**
   * Tests that host diagnostics are withheld from anonymous traffic.
   */
  public function testMetaWithheldFromAnonymous(): void {
    $this->container->get('logs_monitoring.heartbeat')
      ->record(['hostname' => 'web-01', 'os_user' => 'www-data']);

    $this->drupalGet(self::DRUSH_PATH);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseNotContains('web-01');
    $this->assertSession()->responseNotContains('www-data');
  }

  /**
   * Tests that host diagnostics are shown to a site administrator.
   */
  public function testMetaShownToSiteAdministrator(): void {
    $this->container->get('logs_monitoring.heartbeat')
      ->record(['hostname' => 'web-01', 'os_user' => 'www-data']);

    $this->drupalLogin($this->drupalCreateUser(['administer site configuration']));

    $this->drupalGet(self::DRUSH_PATH);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains('web-01');
  }

  /**
   * Tests that the logs endpoint reports a missing log as an outage.
   */
  public function testLogsEndpointFailsOnMissingLog(): void {
    $this->config(LogsMonitoringInterface::CONFIG_NAME)
      ->set('log_configs', [
        [
          'path_to_logs' => '/nonexistent/nope.log',
          'search_words' => 'error',
          'exclude_words' => '',
          'lines_count' => 200,
          'max_age' => LogsMonitoringInterface::DEFAULT_MAX_AGE,
        ],
      ])
      ->save();

    $this->drupalGet(self::LOGS_PATH);
    $this->assertSession()->statusCodeEquals(503);
  }

  /**
   * Tests that the superseded logs path still answers identically.
   *
   * It is already configured in uptime monitors. A monitoring URL that starts
   * answering 404 is the worst kind of breakage, because it looks like healthy
   * silence rather than a failure.
   */
  public function testSupersededLogsPathStillWorks(): void {
    $this->config(LogsMonitoringInterface::CONFIG_NAME)
      ->set('log_configs', [])
      ->save();

    $this->drupalGet(self::LOGS_LEGACY_PATH);
    $this->assertSession()->statusCodeEquals(200);
    $canonical = $this->getSession()->getPage()->getContent();

    $this->drupalGet(self::LOGS_PATH);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSame($canonical, $this->getSession()->getPage()->getContent());
  }

  /**
   * Tests that the superseded path reports failures too, not just successes.
   */
  public function testSupersededLogsPathReportsFailure(): void {
    $this->config(LogsMonitoringInterface::CONFIG_NAME)
      ->set('log_configs', [
        [
          'path_to_logs' => '/nonexistent/nope.log',
          'search_words' => 'error',
          'exclude_words' => '',
          'lines_count' => 200,
          'max_age' => LogsMonitoringInterface::DEFAULT_MAX_AGE,
        ],
      ])
      ->save();

    $this->drupalGet(self::LOGS_LEGACY_PATH);
    $this->assertSession()->statusCodeEquals(503);
  }

  /**
   * Tests that the overview page is not reachable without the permission.
   *
   * The endpoints are deliberately open to anonymous because a monitor cannot
   * authenticate. The page is not: it renders log paths, the CLI host name and
   * the system user Drush runs as.
   */
  public function testOverviewRequiresPermission(): void {
    $this->drupalGet(self::OVERVIEW_PATH);
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->drupalCreateUser(['access site reports']));
    $this->drupalGet(self::OVERVIEW_PATH);
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests that the overview and settings pages are tabs of each other.
   *
   * They live under different roots - reports and configuration - so the tabs
   * are the only thing making each reachable from the other.
   */
  public function testOverviewAndSettingsAreTabs(): void {
    $this->drupalPlaceBlock('local_tasks_block');
    $this->drupalLogin($this->drupalCreateUser(['administer site configuration']));

    $settings_path = '/admin/config/development/logs-monitoring-settings';

    $this->drupalGet(self::OVERVIEW_PATH);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->linkByHrefExists($settings_path);

    // And the same pair of tabs renders on the settings page.
    $this->drupalGet($settings_path);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->linkByHrefExists(self::OVERVIEW_PATH);
  }

  /**
   * Tests that the endpoint links on the overview page are absolute.
   *
   * They exist to be pasted into an uptime monitor, which has no notion of this
   * site's base path.
   */
  public function testOverviewListsAbsoluteEndpointUrls(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer site configuration']));
    $this->drupalGet(self::OVERVIEW_PATH);

    foreach ([self::LOGS_PATH, self::CRON_PATH, self::DRUSH_PATH] as $path) {
      $this->assertSession()->linkByHrefExists($this->baseUrl . $path);
    }
  }

  /**
   * Tests that the overview page shows each check and its live verdict.
   */
  public function testOverviewShowsEveryCheck(): void {
    $this->setAge(LogsMonitoringInterface::STATE_CRON_LAST, 7200);
    $this->container->get('logs_monitoring.heartbeat')
      ->record(['hostname' => 'web-01', 'os_user' => 'www-data']);

    $this->drupalLogin($this->drupalCreateUser(['administer site configuration']));
    $this->drupalGet(self::OVERVIEW_PATH);
    $this->assertSession()->statusCodeEquals(200);

    // Every check is listed, with the failing one reported as such.
    $this->assertSession()->pageTextContains('Logs');
    $this->assertSession()->pageTextContains('Cron');
    $this->assertSession()->pageTextContains('Drush');
    $this->assertSession()->pageTextContains('Problem');
    $this->assertSession()->pageTextContains('503');

    // The heartbeat diagnostics are what a stale heartbeat is debugged with.
    $this->assertSession()->pageTextContains('web-01');
    $this->assertSession()->pageTextContains('www-data');
  }

  /**
   * Tests that the overview page reflects state changes rather than caching.
   */
  public function testOverviewIsNotCached(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer site configuration']));

    $this->setAge(LogsMonitoringInterface::STATE_CRON_LAST, 60);
    $this->drupalGet(self::OVERVIEW_PATH);
    $this->assertSession()->pageTextContains('OK');

    $this->setAge(LogsMonitoringInterface::STATE_CRON_LAST, 7200);
    $this->drupalGet(self::OVERVIEW_PATH);
    $this->assertSession()->pageTextContains('Problem');
  }

  /**
   * Tests that the status report surfaces the same state as the endpoints.
   */
  public function testStatusReport(): void {
    $this->container->get('state')
      ->delete(LogsMonitoringInterface::STATE_DRUSH_LAST);
    $this->setAge(LogsMonitoringInterface::STATE_CRON_LAST, 7200);

    $this->drupalLogin($this->rootUser);
    $this->drupalGet('/admin/reports/status');

    $this->assertSession()->pageTextContains('Logs monitoring: cron');
    $this->assertSession()->pageTextContains('Logs monitoring: Drush heartbeat');
    $this->assertSession()->pageTextContains('No heartbeat has been recorded yet');
  }

}
