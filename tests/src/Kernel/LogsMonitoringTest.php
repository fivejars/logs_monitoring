<?php

namespace Drupal\Tests\logs_monitoring\Kernel;

use Drupal\Core\File\FileSystemInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\logs_monitoring\LogsMonitoringInterface;
use Drupal\logs_monitoring\Plugin\rest\resource\LogsMonitoring;

/**
 * Tests the logs monitoring endpoint's verdict for each log state.
 *
 * @group logs_monitoring
 */
class LogsMonitoringTest extends KernelTestBase {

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
   * Directory holding the fixture logs.
   *
   * @var string
   */
  protected $logDir;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['logs_monitoring']);

    $this->logDir = 'public://logs';
    $this->container->get('file_system')
      ->prepareDirectory($this->logDir, FileSystemInterface::CREATE_DIRECTORY);
  }

  /**
   * Writes a fixture log and returns its real path.
   *
   * @param string $name
   *   File name.
   * @param string $contents
   *   File contents.
   * @param int|null $age
   *   Seconds to backdate the modification time by, or NULL to leave it.
   *
   * @return string
   *   The absolute path to the fixture.
   */
  protected function writeLog(string $name, string $contents, ?int $age = NULL): string {
    $uri = $this->logDir . '/' . $name;
    file_put_contents($uri, $contents);
    $path = $this->container->get('file_system')->realpath($uri);

    if ($age !== NULL) {
      touch($path, $this->container->get('datetime.time')->getRequestTime() - $age);
    }

    return $path;
  }

  /**
   * Configures the module with the given log configs and returns the response.
   *
   * @param array $log_configs
   *   Log configs, with defaults filled in for the keys not given.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The endpoint response.
   */
  protected function request(array $log_configs) {
    $log_configs = array_map(static fn (array $config) => $config + [
      'search_words' => "error\nUncaught PHP Exception",
      'exclude_words' => '',
      'lines_count' => 200,
      'max_age' => LogsMonitoringInterface::DEFAULT_MAX_AGE,
    ], $log_configs);

    $this->config(LogsMonitoringInterface::CONFIG_NAME)
      ->set('log_configs', $log_configs)
      ->save();

    return $this->container->get('plugin.manager.rest')
      ->createInstance('logs_monitoring')
      ->get();
  }

  /**
   * Tests a log with nothing of interest in it.
   */
  public function testCleanLog(): void {
    $path = $this->writeLog('clean.log', "all fine\nstill fine\n");

    $response = $this->request([['path_to_logs' => $path]]);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(LogsMonitoring::STATUS_OK, $data['clean.log']['status']);
  }

  /**
   * Tests a log containing one of the configured error words.
   */
  public function testErrorWordFound(): void {
    $path = $this->writeLog('app.log', "fine\nUncaught PHP Exception: boom\n");

    $response = $this->request([['path_to_logs' => $path]]);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame(LogsMonitoring::STATUS_ERROR, $data['app.log']['status']);
  }

  /**
   * Tests that an excluded line does not raise an error.
   */
  public function testExcludedErrorIgnored(): void {
    $path = $this->writeLog('app.log', "fine\nerror: known noise\n");

    $response = $this->request([
      [
        'path_to_logs' => $path,
        'exclude_words' => 'known noise',
      ],
    ]);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(LogsMonitoring::STATUS_OK, $data['app.log']['status']);
  }

  /**
   * Tests that a missing log is a failure rather than a pass.
   */
  public function testMissingLogFails(): void {
    $response = $this->request([
      ['path_to_logs' => $this->logDir . '/nope.log'],
    ]);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame(LogsMonitoring::STATUS_NOT_FOUND, $data['nope.log']['status']);
  }

  /**
   * Tests that a missing log cannot erase an error found in another log.
   *
   * This is the regression that mattered most: the status code used to be
   * assigned inside the loop, so a later missing log reset an earlier 500 back
   * to 200 and the monitor went green while the site was on fire.
   */
  public function testMissingLogDoesNotMaskEarlierError(): void {
    $broken = $this->writeLog('app.log', "Uncaught PHP Exception: boom\n");

    $response = $this->request([
      ['path_to_logs' => $broken],
      ['path_to_logs' => $this->logDir . '/nope.log'],
    ]);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame(LogsMonitoring::STATUS_ERROR, $data['app.log']['status']);
    $this->assertSame(LogsMonitoring::STATUS_NOT_FOUND, $data['nope.log']['status']);
  }

  /**
   * Tests that a healthy log cannot erase an error found in another log.
   */
  public function testHealthyLogDoesNotMaskEarlierError(): void {
    $broken = $this->writeLog('app.log', "Uncaught PHP Exception: boom\n");
    $clean = $this->writeLog('clean.log', "all fine\n");

    $response = $this->request([
      ['path_to_logs' => $broken],
      ['path_to_logs' => $clean],
    ]);

    $this->assertSame(503, $response->getStatusCode());
  }

  /**
   * Tests that an unreadable log is a failure.
   */
  public function testUnreadableLogFails(): void {
    $path = $this->writeLog('secret.log', "all fine\n");
    chmod($path, 0000);

    if (is_readable($path)) {
      // Running as root, which can read anything; the check cannot be proven.
      $this->markTestSkipped('Test runner can read a 0000 file.');
    }

    $response = $this->request([['path_to_logs' => $path]]);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame(LogsMonitoring::STATUS_UNREADABLE, $data['secret.log']['status']);
  }

  /**
   * Tests that a log nobody has written to for too long is a failure.
   *
   * This is what catches a scheduled writer that stopped running: it writes no
   * error text, so word matching alone would report healthy forever.
   */
  public function testStaleLogFails(): void {
    $path = $this->writeLog('cron.log', "all fine\n", 7200);

    $response = $this->request([
      [
        'path_to_logs' => $path,
        'max_age' => 3600,
      ],
    ]);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame(LogsMonitoring::STATUS_STALE, $data['cron.log']['status']);
    $this->assertGreaterThanOrEqual(7200, $data['cron.log']['age_seconds']);
  }

  /**
   * Tests that a long max age takes a log out of the staleness check.
   *
   * This is how an error-only log is handled: silence is healthy there, so a
   * normal max age would report it stale forever.
   */
  public function testLongMaxAgeToleratesAnOldLog(): void {
    $path = $this->writeLog('php_error.log', "nothing has gone wrong\n", 999999);

    $response = $this->request([
      [
        'path_to_logs' => $path,
        'max_age' => 31536000,
      ],
    ]);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(LogsMonitoring::STATUS_OK, $data['php_error.log']['status']);
  }

  /**
   * Tests that an unset max age falls back to the default rather than skipping.
   *
   * Log configs saved before this check existed have no max_age at all. They
   * must not silently opt out of staleness detection.
   */
  public function testUnsetMaxAgeFallsBackToDefault(): void {
    $path = $this->writeLog('cron.log', "all fine\n", LogsMonitoringInterface::DEFAULT_MAX_AGE + 60);

    $this->config(LogsMonitoringInterface::CONFIG_NAME)
      ->set('log_configs', [
        [
          'path_to_logs' => $path,
          'search_words' => 'error',
          'exclude_words' => '',
          'lines_count' => 200,
        ],
      ])
      ->save();

    $response = $this->container->get('plugin.manager.rest')
      ->createInstance('logs_monitoring')
      ->get();
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame(LogsMonitoring::STATUS_STALE, $data['cron.log']['status']);
  }

  /**
   * Tests that an error word wins over staleness when both apply.
   */
  public function testErrorWinsOverStale(): void {
    $path = $this->writeLog('cron.log', "Uncaught PHP Exception: boom\n", 7200);

    $response = $this->request([
      [
        'path_to_logs' => $path,
        'max_age' => 3600,
      ],
    ]);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame(LogsMonitoring::STATUS_ERROR, $data['cron.log']['status']);
  }

  /**
   * Tests that two logs sharing a basename both appear in the report.
   */
  public function testDuplicateBasenamesBothReported(): void {
    $first = $this->writeLog('shared.log', "all fine\n");
    $other_dir = $this->logDir . '/other';
    $this->container->get('file_system')
      ->prepareDirectory($other_dir, FileSystemInterface::CREATE_DIRECTORY);
    $second = $this->writeLog('other/shared.log', "Uncaught PHP Exception: boom\n");

    $response = $this->request([
      ['path_to_logs' => $first],
      ['path_to_logs' => $second],
    ]);
    $data = json_decode($response->getContent(), TRUE);

    $this->assertSame(503, $response->getStatusCode());
    $this->assertCount(2, $data);
  }

  /**
   * Tests that the response forbids caching.
   */
  public function testResponseIsNotCacheable(): void {
    $path = $this->writeLog('clean.log', "all fine\n");

    $response = $this->request([['path_to_logs' => $path]]);

    $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
  }

}
