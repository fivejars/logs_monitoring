<?php

namespace Drupal\Tests\logs_monitoring_ultimate_cron\Kernel;

use Drupal\Core\Logger\RfcLogLevel;
use Drupal\KernelTests\KernelTestBase;
use Drupal\logs_monitoring\LogsMonitoringInterface;
use Drupal\ultimate_cron\Entity\CronJob;

/**
 * Tests the Ultimate Cron job inspection against real Ultimate Cron.
 *
 * @group logs_monitoring
 */
class CronJobsInspectorTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'serialization',
    'rest',
    'ultimate_cron',
    'logs_monitoring',
    'logs_monitoring_ultimate_cron',
  ];

  /**
   * The inspector under test.
   *
   * @var \Drupal\logs_monitoring_ultimate_cron\CronJobsInspector
   */
  protected $inspector;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['logs_monitoring', 'ultimate_cron']);
    $this->installSchema('ultimate_cron', ['ultimate_cron_log']);
    $this->inspector = $this->container->get('logs_monitoring_ultimate_cron.inspector');
  }

  /**
   * Creates a cron job.
   *
   * @param string $id
   *   The job ID.
   * @param bool $status
   *   Whether the job is enabled.
   *
   * @return \Drupal\ultimate_cron\Entity\CronJob
   *   The saved job.
   */
  protected function createJob(string $id, bool $status = TRUE): CronJob {
    $job = CronJob::create([
      'id' => $id,
      'title' => 'Job ' . $id,
      'status' => $status,
      'module' => 'system',
      'callback' => 'system_cron',
    ]);
    $job->save();

    return $job;
  }

  /**
   * Tests that inspecting jobs raises no warning or notice.
   *
   * This is the regression that matters. The obvious API for this,
   * CronJob::loadLatestLogEntries(), reads a property the Drupal 8+ logger
   * plugins do not have, so it emits "Undefined property" on every request. A
   * warning is not a \Throwable, so it cannot be caught - it just fills the
   * site's log and returns a wrong answer.
   *
   * Scoped to warnings and notices on purpose. Ultimate Cron's own plugin
   * managers raise deprecations that are none of this module's business, and
   * catching those here would make the test fail for someone else's reasons.
   */
  public function testInspectionRaisesNoWarning(): void {
    $this->createJob('job_one');
    $this->createJob('job_two');

    $raised = [];
    $handler = static function ($severity, $message) use (&$raised) {
      $raised[] = $message;
      return TRUE;
    };
    set_error_handler($handler, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);
    try {
      $this->inspector->findProblems();
    }
    finally {
      restore_error_handler();
    }

    $this->assertSame([], $raised);
  }

  /**
   * Tests that a job which has never run is not reported as broken.
   *
   * Ultimate Cron takes the same view: a job that has not run yet is not behind
   * its schedule, because there is nothing to be late relative to.
   */
  public function testJobThatNeverRanIsHealthy(): void {
    $this->createJob('job_one');

    $this->assertSame([], $this->inspector->findProblems());
  }

  /**
   * Tests that a disabled job is ignored.
   */
  public function testDisabledJobIsIgnored(): void {
    $job = $this->createJob('job_one', FALSE);
    $this->logRun($job, RfcLogLevel::ERROR);

    $this->assertSame([], $this->inspector->findProblems());
  }

  /**
   * Tests that a job whose last run logged an error is reported.
   */
  public function testFailedJobIsReported(): void {
    $job = $this->createJob('job_one');
    $this->logRun($job, RfcLogLevel::ERROR, 'Boom in the importer');

    $problems = $this->inspector->findProblems();

    $this->assertCount(1, $problems);
    $this->assertSame('job_one', $problems[0]['job']);
    $this->assertSame('failed', $problems[0]['reason']);
    $this->assertStringContainsString('Boom in the importer', $problems[0]['detail']);
  }

  /**
   * Tests that a run which started and never finished is reported.
   */
  public function testUnfinishedRunIsReported(): void {
    $job = $this->createJob('job_one');
    $this->logRun($job, RfcLogLevel::NOTICE, 'Started', FALSE);

    $problems = $this->inspector->findProblems();

    $this->assertCount(1, $problems);
    $this->assertSame('unfinished', $problems[0]['reason']);
  }

  /**
   * Tests that an excluded job is not reported.
   */
  public function testExcludedJobIsIgnored(): void {
    $job = $this->createJob('job_one');
    $this->logRun($job, RfcLogLevel::ERROR);

    $this->config(LogsMonitoringInterface::CONFIG_NAME)
      ->set('cron.excluded_jobs', ['job_one'])
      ->save();

    $this->assertSame([], $this->inspector->findProblems());
  }

  /**
   * Tests that a healthy completed run is not reported.
   */
  public function testHealthyRunIsAccepted(): void {
    $job = $this->createJob('job_one');
    $this->logRun($job, RfcLogLevel::NOTICE, 'All good');

    $this->assertSame([], $this->inspector->findProblems());
  }

  /**
   * Writes a log entry for a job.
   *
   * @param \Drupal\ultimate_cron\Entity\CronJob $job
   *   The job.
   * @param int $severity
   *   The RfcLogLevel severity to record.
   * @param string $message
   *   The message to record.
   * @param bool $finished
   *   Whether the run completed. An unfinished run has no end time, which is
   *   what a fatal or a killed worker leaves behind.
   */
  protected function logRun(CronJob $job, int $severity, string $message = 'ran', bool $finished = TRUE): void {
    $now = $this->container->get('datetime.time')->getRequestTime();

    $this->container->get('database')->insert('ultimate_cron_log')
      ->fields([
        'lid' => $job->id() . '-' . $now,
        'name' => $job->id(),
        'log_type' => 0,
        'start_time' => $now - 60,
        'end_time' => $finished ? $now - 59 : 0,
        'init_message' => 'Launched',
        'message' => $message,
        'severity' => $severity,
        'uid' => 0,
      ])
      ->execute();
  }

}
