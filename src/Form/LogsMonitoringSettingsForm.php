<?php

namespace Drupal\logs_monitoring\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\logs_monitoring\LogsMonitoringInterface;

/**
 * Settings Form for logs monitoring.
 */
class LogsMonitoringSettingsForm extends ConfigFormBase {

  /**
   * The AJAX wrapper the log configs are re-rendered into.
   */
  const WRAPPER_ID = 'logs-monitoring-logs-wrapper';

  /**
   * Value keys that are allowed to be empty when saving a log config.
   *
   * "actions" is the per-row remove button, not a value.
   */
  const OPTIONAL_LOG_KEYS = ['exclude_words', 'actions'];

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'logs_monitoring_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return [
      LogsMonitoringInterface::CONFIG_NAME,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $settings = $this->config(LogsMonitoringInterface::CONFIG_NAME);
    $config = $settings->get('log_configs') ?? [];

    // Get the number of log configs from configuration (on form load).
    // Otherwise, from in the form state(ajax request).
    if (!$form_state->get('num_lines') && count($config)) {
      $form_state->set('num_lines', count($config));
    }
    $num_lines = $form_state->get('num_lines');
    if ($num_lines === NULL) {
      $form_state->set('num_lines', 1);
      $num_lines = $form_state->get('num_lines');
    }

    // Get a list of fields that were removed.
    $removed_fields = $form_state->get('removed_fields');
    // If no fields have been removed yet we use an empty array.
    if ($removed_fields === NULL) {
      $form_state->set('removed_fields', []);
      $removed_fields = $form_state->get('removed_fields');
    }

    $form['#tree'] = TRUE;
    $form['logs'] = [
      '#type' => 'details',
      '#open' => TRUE,
      '#title' => $this->t('Log configurations'),
      '#prefix' => '<div id="' . self::WRAPPER_ID . '">',
      '#suffix' => '</div>',
    ];

    for ($i = 0; $i < $num_lines; $i++) {
      // Check if field was removed.
      if (in_array($i, $removed_fields)) {
        continue;
      }

      $form['logs'][$i] = [
        '#type' => 'fieldset',
        '#title' => $this->t('Log config') . ' ' . ($i + 1),
        'path_to_logs' => [
          '#type' => 'textfield',
          '#title' => $this->t('Path to the log'),
          '#default_value' => $config[$i]['path_to_logs'] ?? '',
          '#description' => $this->t('Absolute path to the log file.'),
        ],
        'search_words' => [
          '#type' => 'textarea',
          '#title' => $this->t('Error words to search'),
          '#description' => $this->t('Each word/phrase should be from a new line.'),
          '#default_value' => $config[$i]['search_words'] ?? '',
          '#rows' => 5,
        ],
        'exclude_words' => [
          '#type' => 'textarea',
          '#title' => $this->t('Words to exclude'),
          '#description' => $this->t('Lines containing these words will be excluded. Each word/phrase should be from a new line.'),
          '#default_value' => $config[$i]['exclude_words'] ?? '',
          '#rows' => 5,
        ],
        'lines_count' => [
          '#type' => 'number',
          '#title' => $this->t('Count of lines to read'),
          '#description' => $this->t('The count of lines from the end in which the search will be performed.'),
          '#default_value' => $config[$i]['lines_count'] ?? 200,
          '#min' => 1,
        ],
        'max_age' => [
          '#type' => 'number',
          '#title' => $this->t('Max age (seconds)'),
          '#description' => $this->t('Report an error when nothing has been written to this log for this many seconds. This is what detects a process that stopped running instead of failing loudly, since a dead process writes no error text at all. For a log that is only written when something goes wrong, and where silence is therefore healthy, set a deliberately long value such as 31536000 (a year). 3600 = 1 hour, 86400 = 1 day.'),
          '#default_value' => $config[$i]['max_age'] ?? LogsMonitoringInterface::DEFAULT_MAX_AGE,
          '#min' => 1,
          '#required' => TRUE,
        ],
        'actions' => [
          '#type' => 'submit',
          '#value' => $this->t('Remove'),
          '#name' => $i,
          '#submit' => ['::removeCallback'],
          '#ajax' => [
            'callback' => '::addmoreCallback',
            'wrapper' => self::WRAPPER_ID,
          ],
        ],
      ];
    }

    $form['cron'] = [
      '#type' => 'details',
      '#open' => TRUE,
      '#title' => $this->t('Cron monitoring'),
      'max_age' => [
        '#type' => 'number',
        '#title' => $this->t('Cron max age (seconds)'),
        '#description' => $this->t('The cron monitoring endpoint reports an error when cron has not completed within this many seconds. 3600 = 1 hour, 86400 = 1 day.'),
        '#default_value' => $settings->get('cron.max_age') ?: LogsMonitoringInterface::DEFAULT_MAX_AGE,
        '#min' => 1,
        '#required' => TRUE,
      ],
    ];

    $form['drush'] = [
      '#type' => 'details',
      '#open' => TRUE,
      '#title' => $this->t('Drush monitoring'),
      '#description' => $this->t('The heartbeat is recorded by the <code>logs-monitoring:heartbeat</code> Drush command, which has to be scheduled in the system crontab. See the module README for the crontab line.'),
      'max_age' => [
        '#type' => 'number',
        '#title' => $this->t('Drush heartbeat max age (seconds)'),
        '#description' => $this->t('The Drush monitoring endpoint reports an error when the heartbeat has not been recorded within this many seconds. Keep it comfortably above the interval the command is scheduled at, so a single missed run does not raise an alert. 3600 = 1 hour, 86400 = 1 day.'),
        '#default_value' => $settings->get('drush.max_age') ?: LogsMonitoringInterface::DEFAULT_MAX_AGE,
        '#min' => 1,
        '#required' => TRUE,
      ],
    ];

    // Inside the group it adds to, rather than beside "Save configuration"
    // where it reads as a second way to submit the whole form. It also has to
    // live inside the AJAX wrapper so it survives being re-rendered.
    $form['logs']['add_config'] = [
      '#type' => 'submit',
      '#value' => $this->t('Add one more'),
      '#submit' => ['::addOne'],
      '#weight' => 100,
      '#ajax' => [
        'callback' => '::addmoreCallback',
        'wrapper' => self::WRAPPER_ID,
      ],
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * Callback for both ajax buttons.
   *
   * Selects and returns the config's fieldset.
   */
  public function addmoreCallback(array &$form, FormStateInterface $form_state) {
    return $form['logs'];
  }

  /**
   * Submit handler for the "add-one-more" button.
   */
  public function addOne(array &$form, FormStateInterface $form_state) {
    $num_field = $form_state->get('num_lines');
    $form_state->set('num_lines', $num_field + 1);
    $form_state->setRebuild();
  }

  /**
   * Submit handler for the "remove" button.
   */
  public function removeCallback(array &$form, FormStateInterface $form_state) {
    $trigger = $form_state->getTriggeringElement();
    $indexToRemove = $trigger['#name'];

    // Remove the fieldset from $form.
    unset($form['logs'][$indexToRemove]);

    // Keep track of removed fields, so we can add new fields at the bottom.
    $removed_fields = $form_state->get('removed_fields');
    $removed_fields[] = $indexToRemove;
    $form_state->set('removed_fields', $removed_fields);

    // Rebuild form_state.
    $form_state->setRebuild();
  }

  /**
   * Returns the submitted log configs, without the group's own buttons.
   *
   * The "Add one more" button lives inside the logs group so it sits with what
   * it adds to, which means its value arrives alongside the log configs. Only
   * the numeric rows are configs; everything else in there is a control.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array
   *   The submitted log configs, keyed as they were built.
   */
  protected function submittedLogConfigs(FormStateInterface $form_state): array {
    return array_filter($form_state->getValue('logs') ?? [], 'is_array');
  }

  /**
   * All config values should be filled.
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $trigger = $form_state->getTriggeringElement();
    if (isset($trigger['#button_type']) && $trigger['#button_type'] === 'primary') {
      foreach ($this->submittedLogConfigs($form_state) as $key => $config) {
        foreach ($config as $config_key => $config_value) {
          if (in_array($config_key, self::OPTIONAL_LOG_KEYS, TRUE)) {
            continue;
          }
          if (empty($config_value)) {
            $form_state->setError($form['logs'][$key][$config_key], $this->t("Config value can't be empty"));
          }
        }
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $config = $this->config(LogsMonitoringInterface::CONFIG_NAME);

    $log_configs = $this->submittedLogConfigs($form_state);
    foreach ($log_configs as &$log_config) {
      unset($log_config['actions']);
      // Number elements submit strings; the config schema declares integers.
      $log_config['lines_count'] = (int) ($log_config['lines_count'] ?? 0);
      $log_config['max_age'] = (int) ($log_config['max_age'] ?? 0)
        ?: LogsMonitoringInterface::DEFAULT_MAX_AGE;
    }

    // Only the keys this form owns. A submodule can add fields to the same
    // groups and save them from its own handler without the two colliding.
    $config
      ->set('log_configs', $log_configs)
      ->set('cron.max_age', (int) $form_state->getValue(['cron', 'max_age']))
      ->set('drush.max_age', (int) $form_state->getValue(['drush', 'max_age']))
      ->save();
    parent::submitForm($form, $form_state);
  }

}
