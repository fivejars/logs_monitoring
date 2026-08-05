<?php

namespace Drupal\logs_monitoring\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Url;
use Drupal\logs_monitoring\Plugin\rest\resource\LogsMonitoring;
use Drupal\rest\Plugin\Type\ResourcePluginManager;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Serves the monitoring overview and the superseded logs endpoint path.
 */
class MonitoringController extends ControllerBase {

  /**
   * The checks shown on the overview, keyed by REST resource plugin ID.
   */
  const CHECKS = [
    'logs_monitoring' => 'Logs',
    'logs_monitoring_cron' => 'Cron',
    'logs_monitoring_drush' => 'Drush',
  ];

  /**
   * The REST resource plugin manager.
   *
   * @var \Drupal\rest\Plugin\Type\ResourcePluginManager
   */
  protected $resourcePluginManager;

  /**
   * The date formatter.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  protected $dateFormatter;

  /**
   * Constructs a MonitoringController object.
   *
   * @param \Drupal\rest\Plugin\Type\ResourcePluginManager $resource_plugin_manager
   *   The REST resource plugin manager.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $date_formatter
   *   The date formatter.
   */
  public function __construct(ResourcePluginManager $resource_plugin_manager, DateFormatterInterface $date_formatter) {
    $this->resourcePluginManager = $resource_plugin_manager;
    $this->dateFormatter = $date_formatter;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('plugin.manager.rest'),
      $container->get('date.formatter')
    );
  }

  /**
   * Responds to the superseded logs monitoring path.
   *
   * The logs endpoint moved from /admin/reports/logs-monitoring to
   * /admin/reports/monitoring/logs when the cron and Drush checks arrived and
   * the paths were regularised. The old path is kept because it is already
   * configured in uptime monitors, and a monitoring URL that starts answering
   * 404 is the one kind of breakage nobody notices - it looks like a healthy
   * silence.
   *
   * Deliberately not a redirect: whether a 301 is followed is up to the
   * monitor, and one that does not follow would read the redirect status
   * instead of the health verdict. This returns the identical response instead.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The same response the canonical path returns.
   */
  public function logs(): JsonResponse {
    return $this->resourcePluginManager
      ->createInstance('logs_monitoring')
      ->get();
  }

  /**
   * Builds the monitoring overview page.
   *
   * Shows exactly what an uptime monitor polling the endpoints would see, so a
   * disagreement between this page and an alert means the monitor configuration
   * is wrong rather than the check.
   *
   * The checks are run in-process rather than over HTTP. Issuing a request to
   * our own site would have to guess a reachable base URL, would pass through
   * whatever authentication sits in front of the environment, and would show up
   * in the access logs this module reads.
   *
   * @return array
   *   A render array.
   */
  public function overview(): array {
    $results = [];
    foreach (self::CHECKS as $plugin_id => $label) {
      $results[$plugin_id] = $this->runCheck($plugin_id);
    }

    $build = [
      '#cache' => ['max-age' => 0],
    ];

    $build['intro'] = [
      '#markup' => '<p>' . $this->t('The live result of each check, as an uptime monitor polling the endpoint would see it. Anything other than HTTP 200 means the corresponding monitor is currently alerting.') . '</p>',
    ];

    $rows = [];
    foreach ($results as $plugin_id => $result) {
      $healthy = $result['code'] === 200;
      $rows[] = [
        'data' => [
          self::CHECKS[$plugin_id],
          $healthy ? $this->t('OK') : $this->t('Problem'),
          $result['code'],
          $this->summarise($plugin_id, $result),
        ],
        'class' => [$healthy ? 'color-success' : 'color-error'],
      ];
    }

    $build['summary'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Check'),
        $this->t('Status'),
        $this->t('HTTP'),
        $this->t('Detail'),
      ],
      '#rows' => $rows,
    ];

    $build['logs'] = $this->buildLogsDetail($results['logs_monitoring']);
    $build['jobs'] = $this->buildJobsDetail($results['logs_monitoring_cron']);
    $build['drush'] = $this->buildDrushDetail($results['logs_monitoring_drush']);

    $build['endpoints'] = [
      '#type' => 'details',
      '#title' => $this->t('Endpoint URLs'),
      'list' => [
        '#theme' => 'item_list',
        '#items' => $this->buildEndpointLinks(),
      ],
      'note' => [
        '#markup' => '<p>' . $this->t('Point one uptime monitor at each. See the module README for the Uptimerobot walkthrough.') . '</p>',
      ],
    ];

    return $build;
  }

  /**
   * Builds an absolute, openable link per endpoint.
   *
   * Absolute because these are meant to be copied into an uptime monitor, which
   * has no notion of this site's base path.
   *
   * Built from the route names rather than hardcoded paths, so a route that has
   * gone missing is reported instead of rendered as a link that 404s. That is
   * not hypothetical: the REST resource config entities these routes come from
   * are deleted by a configuration import that does not have them, which is the
   * documented way this module breaks quietly.
   *
   * @return array
   *   Render arrays for an item list.
   */
  protected function buildEndpointLinks(): array {
    $items = [];

    foreach (self::CHECKS as $plugin_id => $label) {
      $route = 'rest.' . $plugin_id . '.GET';

      try {
        $url = Url::fromRoute($route)->setAbsolute();
        $items[] = [
          '#type' => 'link',
          '#title' => $url->toString(),
          '#url' => $url,
          '#attributes' => [
            'target' => '_blank',
            'rel' => 'noopener noreferrer',
          ],
        ];
      }
      catch (\Throwable $e) {
        $items[] = [
          '#markup' => $this->t('@label: route @route is missing. Re-import or re-export the REST resource configuration.', [
            '@label' => $label,
            '@route' => $route,
          ]),
        ];
      }
    }

    return $items;
  }

  /**
   * Runs one check and decodes its response.
   *
   * @param string $plugin_id
   *   The REST resource plugin ID.
   *
   * @return array
   *   An array with "code" and "data" keys. A check that throws reports its own
   *   failure rather than taking the whole page down - a broken check is itself
   *   something the reader needs to see.
   */
  protected function runCheck(string $plugin_id): array {
    try {
      $response = $this->resourcePluginManager->createInstance($plugin_id)->get();

      return [
        'code' => $response->getStatusCode(),
        'data' => json_decode($response->getContent(), TRUE) ?? [],
      ];
    }
    catch (\Throwable $e) {
      return [
        'code' => 500,
        'data' => [],
        'error' => $e->getMessage(),
      ];
    }
  }

  /**
   * Builds the one-line summary for a check.
   *
   * @param string $plugin_id
   *   The REST resource plugin ID.
   * @param array $result
   *   The result from self::runCheck().
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|string
   *   The summary.
   */
  protected function summarise(string $plugin_id, array $result) {
    if (isset($result['error'])) {
      return $this->t('The check itself failed: @message', ['@message' => $result['error']]);
    }

    if ($plugin_id === 'logs_monitoring') {
      $unhealthy = array_filter(
        $result['data'],
        static fn ($report) => ($report['status'] ?? '') !== LogsMonitoring::STATUS_OK
      );

      if (!$result['data']) {
        return $this->t('No logs are configured.');
      }

      return $unhealthy
        ? $this->t('@bad of @total configured logs need attention.', [
          '@bad' => count($unhealthy),
          '@total' => count($result['data']),
        ])
        : $this->t('All @total configured logs are healthy.', ['@total' => count($result['data'])]);
    }

    $data = $result['data'];
    $age = $data['age_seconds'] ?? NULL;

    if ($age === NULL) {
      return $this->t('Status: @status. It has never completed on this site.', [
        '@status' => $data['status'] ?? '?',
      ]);
    }

    $summary = $this->t('Status: @status. Last completed @ago ago, threshold @threshold.', [
      '@status' => $data['status'] ?? '?',
      '@ago' => $this->dateFormatter->formatInterval((int) $age),
      '@threshold' => $this->dateFormatter->formatInterval((int) ($data['threshold'] ?? 0)),
    ]);

    if (!empty($data['failing_jobs'])) {
      return $this->t('@summary @count job(s) need attention.', [
        '@summary' => $summary,
        '@count' => count($data['failing_jobs']),
      ]);
    }

    return $summary;
  }

  /**
   * Builds the per-log detail table.
   *
   * @param array $result
   *   The logs check result.
   *
   * @return array
   *   A render array.
   */
  protected function buildLogsDetail(array $result): array {
    if (!$result['data']) {
      return [];
    }

    $rows = [];
    foreach ($result['data'] as $name => $report) {
      $status = $report['status'] ?? '?';
      $age = $report['age_seconds'] ?? NULL;
      $rows[] = [
        'data' => [
          $name,
          $status,
          $report['last_modified'] ?? $this->t('n/a'),
          $age === NULL ? $this->t('n/a') : $this->t('@ago ago', [
            '@ago' => $this->dateFormatter->formatInterval((int) $age),
          ]),
        ],
        'class' => [$status === LogsMonitoring::STATUS_OK ? 'color-success' : 'color-error'],
      ];
    }

    return [
      '#type' => 'details',
      '#title' => $this->t('Logs'),
      '#open' => TRUE,
      'table' => [
        '#type' => 'table',
        '#header' => [
          $this->t('Log'),
          $this->t('Status'),
          $this->t('Last modified'),
          $this->t('Age'),
        ],
        '#rows' => $rows,
      ],
    ];
  }

  /**
   * Builds the failing Ultimate Cron jobs table.
   *
   * @param array $result
   *   The cron check result.
   *
   * @return array
   *   A render array, empty when there is nothing to show.
   */
  protected function buildJobsDetail(array $result): array {
    if (empty($result['data']['jobs_checked'])) {
      return [];
    }

    $problems = $result['data']['failing_jobs'] ?? [];

    if (!$problems) {
      return [
        '#type' => 'details',
        '#title' => $this->t('Cron jobs'),
        'text' => [
          '#markup' => '<p>' . $this->t('Every enabled Ultimate Cron job ran successfully and on schedule.') . '</p>',
        ],
      ];
    }

    $rows = [];
    foreach ($problems as $problem) {
      $rows[] = [
        'data' => [
          $problem['title'] ?? '',
          $problem['job'] ?? '',
          $problem['reason'] ?? '',
          $problem['detail'] ?? '',
        ],
        'class' => ['color-error'],
      ];
    }

    return [
      '#type' => 'details',
      '#title' => $this->t('Cron jobs needing attention'),
      '#open' => TRUE,
      'table' => [
        '#type' => 'table',
        '#header' => [
          $this->t('Job'),
          $this->t('ID'),
          $this->t('Reason'),
          $this->t('Detail'),
        ],
        '#rows' => $rows,
      ],
    ];
  }

  /**
   * Builds the Drush heartbeat diagnostics table.
   *
   * @param array $result
   *   The Drush check result.
   *
   * @return array
   *   A render array, empty when no diagnostics were returned.
   */
  protected function buildDrushDetail(array $result): array {
    $meta = $result['data']['meta'] ?? [];

    if (!$meta) {
      return [];
    }

    $rows = [];
    foreach ($meta as $key => $value) {
      $rows[] = [$key, is_scalar($value) ? (string) $value : json_encode($value)];
    }

    return [
      '#type' => 'details',
      '#title' => $this->t('Drush heartbeat diagnostics'),
      'description' => [
        '#markup' => '<p>' . $this->t('Recorded by the last successful run of the heartbeat command. These describe the CLI environment, which is what a stale heartbeat usually comes down to.') . '</p>',
      ],
      'table' => [
        '#type' => 'table',
        '#header' => [$this->t('Key'), $this->t('Value')],
        '#rows' => $rows,
      ],
    ];
  }

}
