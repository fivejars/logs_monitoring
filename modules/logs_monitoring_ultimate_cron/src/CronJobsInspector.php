<?php

namespace Drupal\logs_monitoring_ultimate_cron;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\logs_monitoring\LogsMonitoringInterface;

/**
 * Reports Ultimate Cron jobs that failed, crashed or fell behind schedule.
 *
 * The cron endpoint on its own can only ever give a whole-run verdict, because
 * "system.cron_last" is a single timestamp. Ultimate Cron runs each job
 * independently and catches per-job failures so one bad job cannot stop the
 * others - which is useful, but means a single broken job leaves that timestamp
 * looking perfectly healthy.
 *
 * This module depends on ultimate_cron, so unlike the rest of logs_monitoring
 * nothing here has to ask whether it is installed.
 */
class CronJobsInspector {

  /**
   * The Ultimate Cron job entity type ID.
   */
  const JOB_ENTITY_TYPE = 'ultimate_cron_job';

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * Constructs a CronJobsInspector object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    ConfigFactoryInterface $config_factory,
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->configFactory = $config_factory;
  }

  /**
   * Returns the jobs that need attention.
   *
   * @return array
   *   A list of problems, each with "job", "title", "reason" and "detail" keys.
   *   Empty when every enabled job is healthy.
   */
  public function findProblems(): array {
    $settings = $this->configFactory->get(LogsMonitoringInterface::CONFIG_NAME);

    // The same threshold the whole-run check uses. Ultimate Cron's own catch-up
    // tolerance defaults to 0, so a job counts as behind the moment its
    // scheduled time passes and before the launcher reaches it - reporting that
    // immediately would flap on every poll.
    $grace = (int) $settings->get('cron.max_age') ?: LogsMonitoringInterface::DEFAULT_MAX_AGE;
    $excluded = $settings->get('cron.excluded_jobs') ?? [];

    $jobs = [];
    foreach ($this->loadJobs() as $id => $job) {
      // Disabled jobs are not expected to run, and an excluded job is one the
      // site has decided not to gate alerting on.
      if (!$job->status() || in_array($id, $excluded, TRUE)) {
        continue;
      }
      $jobs[$id] = $job;
    }

    if (!$jobs) {
      return [];
    }

    $log_entries = $this->loadLogEntries($jobs);

    $problems = [];
    foreach ($jobs as $id => $job) {
      $problem = $this->inspectJob($job, $log_entries[$id] ?? NULL, $grace);
      if ($problem) {
        $problems[] = ['job' => $id, 'title' => (string) $job->getTitle()] + $problem;
      }
    }

    return $problems;
  }

  /**
   * Inspects one job.
   *
   * @param object $job
   *   The Ultimate Cron job.
   * @param object|null $log_entry
   *   Its latest scheduled log entry, if one could be loaded.
   * @param int $grace
   *   Seconds a job may be behind schedule before it is reported.
   *
   * @return array
   *   A partial problem with "reason" and "detail" keys, or an empty array when
   *   the job is healthy.
   */
  protected function inspectJob($job, $log_entry, int $grace): array {
    // A job whose last run logged an error is the case that matters most: it
    // ran, it failed, and Ultimate Cron swallowed the failure by design so the
    // rest of cron could continue.
    $severity = $log_entry->severity ?? -1;
    if ($severity >= 0 && $severity <= RfcLogLevel::ERROR) {
      return [
        'reason' => 'failed',
        'detail' => $this->truncate((string) ($log_entry->message ?: $log_entry->init_message)),
      ];
    }

    // A start time with no end time means the run began and never finished - a
    // fatal, an OOM or a killed worker. Skip a job that is legitimately running
    // right now, which looks identical until it finishes.
    $started = (float) ($log_entry->start_time ?? 0);
    $ended = (float) ($log_entry->end_time ?? 0);
    if ($started > 0 && $ended <= 0 && !$this->isRunning($job)) {
      return [
        'reason' => 'unfinished',
        'detail' => 'Last run started but never completed.',
      ];
    }

    // Finally, a job that should have run by now and has not.
    $behind = $this->behindSeconds($job);
    if ($behind !== NULL && $behind > $grace) {
      return [
        'reason' => 'behind',
        'detail' => sprintf('Behind schedule by %d seconds.', $behind),
      ];
    }

    return [];
  }

  /**
   * Loads all job entities.
   *
   * @return array
   *   Job entities keyed by ID, or an empty array if they cannot be loaded.
   */
  protected function loadJobs(): array {
    try {
      return $this->entityTypeManager
        ->getStorage(self::JOB_ENTITY_TYPE)
        ->loadMultiple();
    }
    catch (\Throwable $e) {
      return [];
    }
  }

  /**
   * Loads the latest scheduled log entry for each job.
   *
   * Grouped by logger so each one resolves its jobs in a single query - the
   * database logger does that on MySQL - because this endpoint is polled
   * continuously.
   *
   * Deliberately not CronJob::loadLatestLogEntries(). That static reads
   * "$job->getPlugin('logger')->name", a property the Drupal 8+ logger plugins
   * do not have, so it raises "Undefined property" and groups every job under
   * an empty key. Note that an undefined property is a PHP warning, not a
   * \Throwable, so calling it cannot be made safe with a try/catch: the warning
   * reaches the site's error log and the caller still gets a wrong result.
   *
   * @param array $jobs
   *   Job entities keyed by ID.
   *
   * @return array
   *   Log entries keyed by job ID. A job whose entry cannot be loaded maps to
   *   NULL rather than being dropped, so the caller still sees it.
   */
  protected function loadLogEntries(array $jobs): array {
    if (!$jobs) {
      return [];
    }

    // Jobs can use different loggers, which is the grouping the broken static
    // was there to do.
    $by_logger = [];
    foreach ($jobs as $id => $job) {
      $by_logger[$job->getLoggerId()][$id] = $job;
    }

    $entries = [];
    foreach ($by_logger as $group) {
      try {
        $logger = reset($group)->getPlugin('logger');
        $entries += $logger->loadLatestLogEntries($group, [ULTIMATE_CRON_LOG_TYPE_NORMAL]);
      }
      catch (\Throwable $e) {
        // Fall back to one query per job rather than losing the whole group.
        foreach ($group as $id => $job) {
          try {
            $entries[$id] = $job->loadLatestLogEntry();
          }
          catch (\Throwable $e) {
            $entries[$id] = NULL;
          }
        }
      }
    }

    return $entries;
  }

  /**
   * Returns how many seconds a job is behind its own schedule.
   *
   * @param object $job
   *   The Ultimate Cron job.
   *
   * @return int|null
   *   Seconds behind, or NULL when the job is on schedule or cannot be judged.
   */
  protected function behindSeconds($job): ?int {
    try {
      $behind = $job->isBehindSchedule();
    }
    catch (\Throwable $e) {
      return NULL;
    }

    // Ultimate Cron returns FALSE when the job is not behind, and the number of
    // seconds when it is.
    return $behind === FALSE ? NULL : (int) $behind;
  }

  /**
   * Whether the job is executing right now.
   *
   * @param object $job
   *   The Ultimate Cron job.
   *
   * @return bool
   *   TRUE when the job holds its lock.
   */
  protected function isRunning($job): bool {
    try {
      return (bool) $job->isLocked();
    }
    catch (\Throwable $e) {
      return FALSE;
    }
  }

  /**
   * Shortens a log message for inclusion in a monitoring response.
   *
   * @param string $message
   *   The message.
   *
   * @return string
   *   A single-line, length-capped message.
   */
  protected function truncate(string $message): string {
    $message = trim(preg_replace('/\s+/', ' ', strip_tags($message)));

    if ($message === '') {
      return 'Last run logged an error with no message.';
    }

    return mb_strlen($message) > 200 ? mb_substr($message, 0, 197) . '...' : $message;
  }

}
