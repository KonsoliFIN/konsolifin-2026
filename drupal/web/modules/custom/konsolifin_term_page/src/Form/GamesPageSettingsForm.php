<?php

declare(strict_types=1);

namespace Drupal\konsolifin_term_page\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\taxonomy\Entity\Term;

/**
 * Configuration form for the games page settings.
 *
 * Allows administrators to select three featured peli terms and configure
 * Google Analytics access for the games page at /pelit.
 */
class GamesPageSettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['konsolifin_term_page.games_page_settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'konsolifin_term_page_games_page_settings';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('konsolifin_term_page.games_page_settings');

    $form['#attached']['library'][] = 'konsolifin_term_page/admin-form';

    $form['top_games'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Top Games'),
    ];

    for ($i = 1; $i <= 3; $i++) {
      $default_value = NULL;
      $tid = $config->get("top_game_{$i}");
      if ($tid) {
        $term = Term::load($tid);
        if ($term) {
          $default_value = $term;
        }
      }

      $form['top_games']["top_game_{$i}"] = [
        '#type' => 'entity_autocomplete',
        '#target_type' => 'taxonomy_term',
        '#selection_settings' => [
          'target_bundles' => ['peli' => 'peli'],
        ],
        '#title' => $this->t('Top game @number', ['@number' => $i]),
        '#default_value' => $default_value,
        '#attributes' => [
          'autocomplete' => 'off',
          'data-1p-ignore' => '',
        ],
      ];
    }

    $form['google_analytics'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Google Analytics Settings'),
      '#description' => $this->t('Used for the "most discussed games" list. The service account must have Viewer access to the GA4 property.'),
    ];

    $form['google_analytics']['ga_property_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('GA4 property ID'),
      '#description' => $this->t('The numeric property ID, e.g. 123456789 (not the G-XXXX measurement ID).'),
      '#default_value' => $config->get('ga_property_id') ?? '',
    ];

    $form['google_analytics']['ga_thread_dimension'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Forum thread ID dimension'),
      '#description' => $this->t('The API name of the custom dimension containing the forum thread ID, e.g. customEvent:thread_id.'),
      '#default_value' => $config->get('ga_thread_dimension') ?? '',
    ];

    $form['google_analytics']['ga_date_range_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Date range (days)'),
      '#description' => $this->t('How many days back page views are counted.'),
      '#min' => 1,
      '#max' => 365,
      '#default_value' => $config->get('ga_date_range_days') ?? 7,
    ];

    $hasKey = !empty($config->get('ga_service_account_key'));
    $form['google_analytics']['ga_service_account_key'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Service account key (JSON)'),
      '#description' => $hasKey
        ? $this->t('A key is saved. Leave empty to keep it, or paste a new JSON key to replace it.')
        : $this->t('Paste the contents of the service account JSON key file.'),
      '#default_value' => '',
      '#rows' => 4,
      '#attributes' => [
        'autocomplete' => 'off',
        'data-1p-ignore' => '',
      ],
    ];

    $form['google_analytics']['ga_help'] = [
      '#type' => 'details',
      '#title' => $this->t('How to get the service account key'),
      '#open' => FALSE,
      'steps' => [
        '#theme' => 'item_list',
        '#list_type' => 'ol',
        '#items' => [
          $this->t('Open the <a href=":url" target="_blank" rel="noopener">Google Cloud Console</a> and select (or create) a project.', [':url' => 'https://console.cloud.google.com/']),
          $this->t('In <em>APIs &amp; Services → Library</em>, find <em>Google Analytics Data API</em> and enable it for the project.'),
          $this->t('In <em>IAM &amp; Admin → Service Accounts</em>, click <em>Create service account</em>. Give it a name; it needs no Google Cloud roles.'),
          $this->t('Open the new service account, go to the <em>Keys</em> tab and choose <em>Add key → Create new key → JSON</em>. A JSON file is downloaded.'),
          $this->t('Open the JSON file in a text editor and paste its entire contents into the <em>Service account key (JSON)</em> field above.'),
          $this->t('Copy the service account email (the <code>client_email</code> value in the file). In <a href=":url" target="_blank" rel="noopener">Google Analytics</a>, go to <em>Admin → Property access management</em> and add that email with the <em>Viewer</em> role.', [':url' => 'https://analytics.google.com/']),
        ],
      ],
      'other' => [
        '#theme' => 'item_list',
        '#title' => $this->t('Other fields'),
        '#items' => [
          $this->t('<strong>GA4 property ID</strong>: Google Analytics <em>Admin → Property settings → Property details</em>.'),
          $this->t('<strong>Forum thread ID dimension</strong>: Google Analytics <em>Admin → Custom definitions</em>. The API name of an event-scoped dimension is <code>customEvent:</code> followed by its event parameter name.'),
        ],
      ],
      'note' => [
        '#markup' => '<p>' . $this->t('If key creation is blocked, your Google Cloud organization policy (<code>iam.disableServiceAccountKeyCreation</code>) must allow it for this project. Keep the downloaded file safe and delete it once the key is saved here.') . '</p>',
      ],
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    for ($i = 1; $i <= 3; $i++) {
      $tid = $form_state->getValue("top_game_{$i}");
      if (!empty($tid)) {
        $term = Term::load($tid);
        if (!$term) {
          $form_state->setErrorByName("top_game_{$i}", $this->t('The selected term for top game @number does not exist.', ['@number' => $i]));
        }
        elseif ($term->bundle() !== 'peli') {
          $form_state->setErrorByName("top_game_{$i}", $this->t('The selected term for top game @number must belong to the peli vocabulary.', ['@number' => $i]));
        }
      }
    }

    $propertyId = trim((string) $form_state->getValue('ga_property_id'));
    if ($propertyId !== '' && !ctype_digit($propertyId)) {
      $form_state->setErrorByName('ga_property_id', $this->t('The GA4 property ID must be numeric.'));
    }

    $key = trim((string) $form_state->getValue('ga_service_account_key'));
    if ($key !== '') {
      $decoded = json_decode($key, TRUE);
      if (!is_array($decoded) || empty($decoded['client_email']) || empty($decoded['private_key'])) {
        $form_state->setErrorByName('ga_service_account_key', $this->t('The service account key must be a JSON key file containing client_email and private_key.'));
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $config = $this->config('konsolifin_term_page.games_page_settings');
    $config
      ->set('top_game_1', $form_state->getValue('top_game_1'))
      ->set('top_game_2', $form_state->getValue('top_game_2'))
      ->set('top_game_3', $form_state->getValue('top_game_3'))
      ->set('ga_property_id', trim((string) $form_state->getValue('ga_property_id')))
      ->set('ga_thread_dimension', trim((string) $form_state->getValue('ga_thread_dimension')))
      ->set('ga_date_range_days', (int) $form_state->getValue('ga_date_range_days'));

    $key = trim((string) $form_state->getValue('ga_service_account_key'));
    if ($key !== '') {
      $config->set('ga_service_account_key', $key);
    }
    $config->save();

    parent::submitForm($form, $form_state);
  }

}
