<?php

namespace Drupal\Tests\logs_monitoring\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\logs_monitoring\LogsMonitoringInterface;

/**
 * Tests that the settings form saves what it is given.
 *
 * @group logs_monitoring
 */
class LogsMonitoringSettingsFormTest extends KernelTestBase {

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
   * Submits the settings form with the given values.
   *
   * @param array $values
   *   Values keyed as the form builds them.
   */
  protected function submit(array $values): void {
    $form_state = new FormState();
    $form_state->setValues($values);
    $this->container->get('form_builder')
      ->submitForm('Drupal\logs_monitoring\Form\LogsMonitoringSettingsForm', $form_state);
  }

  /**
   * Tests that the thresholds and log configs round-trip into config.
   */
  public function testSavesThresholdsAndLogConfigs(): void {
    $this->submit([
      'logs' => [
        0 => [
          'path_to_logs' => '/var/log/cron.log',
          'search_words' => 'error',
          'exclude_words' => '',
          'lines_count' => '200',
          'max_age' => '900',
          'actions' => 'Remove',
        ],
      ],
      'cron' => ['max_age' => '120'],
      'drush' => ['max_age' => '240'],
    ]);

    $settings = $this->config(LogsMonitoringInterface::CONFIG_NAME);

    $this->assertSame(120, $settings->get('cron.max_age'));
    $this->assertSame(240, $settings->get('drush.max_age'));

    $logs = $settings->get('log_configs');
    $this->assertCount(1, $logs);
    $this->assertSame('/var/log/cron.log', $logs[0]['path_to_logs']);
    // Number elements submit strings; the schema declares integers.
    $this->assertSame(200, $logs[0]['lines_count']);
    $this->assertSame(900, $logs[0]['max_age']);
    // The per-row Remove button is a control, not a stored value.
    $this->assertArrayNotHasKey('actions', $logs[0]);
  }

  /**
   * Tests that the "Add one more" button is not stored as a log config.
   *
   * It lives inside the logs group so it sits with what it adds to, which means
   * its value arrives alongside the log configs. Treating it as one would fatal
   * on a string offset, or write nonsense into log_configs.
   */
  public function testAddButtonIsNotSavedAsLogConfig(): void {
    $this->submit([
      'logs' => [
        0 => [
          'path_to_logs' => '/var/log/cron.log',
          'search_words' => 'error',
          'exclude_words' => '',
          'lines_count' => '200',
          'max_age' => '900',
        ],
        'add_config' => 'Add one more',
      ],
      'cron' => ['max_age' => '120'],
      'drush' => ['max_age' => '240'],
    ]);

    $logs = $this->config(LogsMonitoringInterface::CONFIG_NAME)->get('log_configs');

    $this->assertCount(1, $logs);
    $this->assertArrayNotHasKey('add_config', $logs);
    $this->assertSame('/var/log/cron.log', $logs[0]['path_to_logs']);
  }

  /**
   * Tests that an unset per-log max age falls back to the default.
   */
  public function testMissingMaxAgeFallsBackToDefault(): void {
    $this->submit([
      'logs' => [
        0 => [
          'path_to_logs' => '/var/log/cron.log',
          'search_words' => 'error',
          'exclude_words' => '',
          'lines_count' => '200',
        ],
      ],
      'cron' => ['max_age' => '3600'],
      'drush' => ['max_age' => '3600'],
    ]);

    $logs = $this->config(LogsMonitoringInterface::CONFIG_NAME)->get('log_configs');

    $this->assertSame(LogsMonitoringInterface::DEFAULT_MAX_AGE, $logs[0]['max_age']);
  }

  /**
   * Tests that an unrelated group's keys are left alone.
   *
   * The submodule saves cron.excluded_jobs from its own handler. This form must
   * not clobber it by writing the whole group.
   */
  public function testDoesNotClobberOtherKeysInTheGroup(): void {
    $this->config(LogsMonitoringInterface::CONFIG_NAME)
      ->set('cron.excluded_jobs', ['node_cron'])
      ->save();

    $this->submit([
      'logs' => [],
      'cron' => ['max_age' => '120'],
      'drush' => ['max_age' => '240'],
    ]);

    $settings = $this->config(LogsMonitoringInterface::CONFIG_NAME);

    $this->assertSame(120, $settings->get('cron.max_age'));
    $this->assertSame(['node_cron'], $settings->get('cron.excluded_jobs'));
  }

}
