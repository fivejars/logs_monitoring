<?php

namespace Drupal\logs_monitoring;

/**
 * Shared names and defaults for the logs monitoring checks.
 *
 * These live in one place because they are needed from unrelated layers - the
 * REST resources, the settings form, the Drush command and hook_requirements -
 * and duplicating them is how the three checks drift apart.
 *
 * The update hooks in logs_monitoring.install reference these too, so treat
 * every name here as permanent: an update hook still has to run on a site
 * upgrading from an old release, and renaming or removing a constant it depends
 * on would break that upgrade path. Add new constants rather than repurposing
 * existing ones.
 */
interface LogsMonitoringInterface {

  /**
   * The module's configuration object name.
   */
  const CONFIG_NAME = 'logs_monitoring.settings';

  /**
   * Threshold in seconds used when none is configured.
   *
   * Every threshold in this module is a "max_age" key nested under what it
   * applies to: cron.max_age, drush.max_age, and one per entry of log_configs.
   */
  const DEFAULT_MAX_AGE = 3600;

  /**
   * State key holding the Drush heartbeat payload.
   */
  const STATE_DRUSH_LAST = 'logs_monitoring.drush_last';

  /**
   * State key, owned by core, holding the time cron last completed.
   */
  const STATE_CRON_LAST = 'system.cron_last';

  /**
   * Status reported when a check has completed within its threshold.
   */
  const STATUS_OK = 'ok';

  /**
   * Status reported when a check completed, but too long ago.
   */
  const STATUS_STALE = 'stale';

  /**
   * Status reported when a check ran recently but part of its work is broken.
   *
   * Used for an Ultimate Cron site where cron itself is firing but an
   * individual job failed, crashed or fell behind its own schedule.
   */
  const STATUS_DEGRADED = 'degraded';

  /**
   * Status reported when a check has never completed on this site.
   */
  const STATUS_NEVER = 'never';

}
