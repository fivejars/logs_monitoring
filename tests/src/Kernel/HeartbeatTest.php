<?php

namespace Drupal\Tests\logs_monitoring\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\logs_monitoring\LogsMonitoringInterface;

/**
 * Tests the heartbeat storage.
 *
 * @group logs_monitoring
 */
class HeartbeatTest extends KernelTestBase {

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
   * The heartbeat storage under test.
   *
   * @var \Drupal\logs_monitoring\Heartbeat
   */
  protected $heartbeat;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->heartbeat = $this->container->get('logs_monitoring.heartbeat');
  }

  /**
   * Tests that a recorded heartbeat round-trips with its diagnostics.
   */
  public function testRecordAndRead(): void {
    $written = $this->heartbeat->record(['hostname' => 'web-01']);
    $read = $this->heartbeat->read();

    $this->assertSame($written['ts'], $read['ts']);
    $this->assertSame('web-01', $read['hostname']);
    $this->assertNotEmpty($read['iso']);
  }

  /**
   * Tests that diagnostics cannot overwrite the timestamp.
   */
  public function testMetaCannotOverwriteTimestamp(): void {
    $written = $this->heartbeat->record(['ts' => 1]);

    $this->assertNotSame(1, $written['ts']);
    $this->assertSame($written['ts'], $this->heartbeat->read()['ts']);
  }

  /**
   * Tests that no heartbeat reads as NULL rather than as zero.
   */
  public function testNeverRecorded(): void {
    $this->assertNull($this->heartbeat->read());
  }

  /**
   * Tests that a deleted heartbeat reads as NULL.
   */
  public function testDelete(): void {
    $this->heartbeat->record();
    $this->heartbeat->delete();

    $this->assertNull($this->heartbeat->read());
  }

  /**
   * Tests that a bare integer is accepted as a heartbeat.
   *
   * The README documents "drush state:set ... --input-format=integer" as the
   * way to simulate a stale heartbeat, so this shape has to keep working.
   */
  public function testBareIntegerIsAccepted(): void {
    $this->container->get('state')
      ->set(LogsMonitoringInterface::STATE_DRUSH_LAST, 12345);

    $this->assertSame(12345, $this->heartbeat->read()['ts']);
  }

  /**
   * Tests that a numeric string is accepted too.
   */
  public function testNumericStringIsAccepted(): void {
    $this->container->get('state')
      ->set(LogsMonitoringInterface::STATE_DRUSH_LAST, '12345');

    $this->assertSame(12345, $this->heartbeat->read()['ts']);
  }

  /**
   * Tests the values that must not be mistaken for a heartbeat.
   *
   * A garbage value has to read as "never recorded" rather than as a timestamp
   * of 0, which would be reported as a very stale heartbeat instead of a
   * missing one.
   *
   * @dataProvider unusableValues
   */
  public function testUnusableValuesReadAsNever($value): void {
    $this->container->get('state')
      ->set(LogsMonitoringInterface::STATE_DRUSH_LAST, $value);

    $this->assertNull($this->heartbeat->read());
  }

  /**
   * Data provider for testUnusableValuesReadAsNever().
   */
  public static function unusableValues(): array {
    return [
      'empty string' => [''],
      'zero' => [0],
      'negative' => [-1],
      'non-numeric string' => ['broken'],
      'array without ts' => [['hostname' => 'web-01']],
      'array with empty ts' => [['ts' => 0]],
    ];
  }

}
