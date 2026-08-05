<?php

/**
 * @file
 * Hooks provided by the Logs monitoring module.
 */

/**
 * Reports problems that make a check unhealthy beyond its own staleness.
 *
 * A fresh timestamp only proves the thing ran recently, not that the work it
 * was supposed to do succeeded. Anything that can tell the difference reports
 * it here, and the check answers 503 with status "degraded" even though its
 * timestamp is current.
 *
 * @param string $check
 *   The check being evaluated: "cron" or "drush".
 *
 * @return array
 *   A list of problems. Each should carry at least a "reason" and a "detail"
 *   key; anything else is passed through to the response untouched. Return an
 *   empty array when there is nothing to report.
 *
 * @see \Drupal\logs_monitoring\Plugin\rest\resource\StalenessResourceBase::getProblems()
 */
function hook_logs_monitoring_problems(string $check): array {
  if ($check !== 'cron') {
    return [];
  }

  return [
    [
      'reason' => 'failed',
      'detail' => 'The nightly import logged an error on its last run.',
    ],
  ];
}

/**
 * Alters the body of a monitoring check's response.
 *
 * Use this to add detail an operator needs in order to act - naming what broke,
 * rather than only that something did. Do not remove the keys the check itself
 * sets: an uptime monitor reads the status code, but a human reads this.
 *
 * @param array $data
 *   The response data, by reference.
 * @param string $check
 *   The check being evaluated: "cron" or "drush".
 *
 * @see \Drupal\logs_monitoring\Plugin\rest\resource\StalenessResourceBase::get()
 */
function hook_logs_monitoring_response_alter(array &$data, string $check): void {
  if ($check === 'cron') {
    $data['jobs_checked'] = TRUE;
  }
}
