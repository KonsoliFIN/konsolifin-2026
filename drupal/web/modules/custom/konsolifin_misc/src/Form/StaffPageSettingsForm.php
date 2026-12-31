<?php

declare(strict_types=1);

namespace Drupal\konsolifin_misc\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\konsolifin_misc\Service\StaffListService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Configuration form for /toimitus management team titles and display order.
 */
class StaffPageSettingsForm extends ConfigFormBase {

  /**
   * Constructs a StaffPageSettingsForm object.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typedConfigManager,
    protected StaffListService $staffListService,
  ) {
    parent::__construct($config_factory, $typedConfigManager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('konsolifin_misc.staff_list'),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return [StaffListService::SETTINGS_CONFIG];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'konsolifin_misc_staff_page_settings';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $members = $this->staffListService->getOrderedBoardMembers();

    $form['help'] = [
      '#type' => 'item',
      '#markup' => '<p>' . $this->t('Määritä johtoryhmän jäsenten tittelit (näytetään vain <a href=":url">/toimitus-sivulla</a>) sekä järjestys, jossa johtoryhmän jäsenet esitetään. Voit muuttaa järjestystä raahaamalla rivejä.', [
        ':url' => Url::fromRoute('konsolifin.staff_list')->toString(),
      ]) . '</p>',
    ];

    $form['board_members'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Jäsen'),
        $this->t('Titteli (/toimitus-sivulla)'),
        $this->t('Järjestys'),
      ],
      '#empty' => $this->t('Johtoryhmä-roolissa ei ole tällä hetkellä aktiivisia käyttäjiä.'),
      '#tabledrag' => [
        [
          'action' => 'order',
          'relationship' => 'sibling',
          'group' => 'board-member-weight',
        ],
      ],
    ];

    $delta = max(20, count($members));
    foreach ($members as $index => $member) {
      $uid = $member['uid'];
      $displayLabel = $member['name'];
      if ($member['account_name'] !== '' && $member['account_name'] !== $member['name']) {
        $displayLabel .= ' (' . $member['account_name'] . ')';
      }

      $form['board_members'][$uid] = [
        '#attributes' => ['class' => ['draggable']],
        '#weight' => $index,
        'member' => [
          '#type' => 'link',
          '#title' => $displayLabel,
          '#url' => Url::fromRoute('entity.user.canonical', ['user' => $uid]),
        ],
        'title' => [
          '#type' => 'textfield',
          '#title' => $this->t('Titteli (@name)', ['@name' => $member['name']]),
          '#title_display' => 'invisible',
          '#default_value' => $member['title'],
          '#maxlength' => 128,
          '#placeholder' => $this->t('esim. Vastaava päätoimittaja'),
        ],
        'weight' => [
          '#type' => 'weight',
          '#title' => $this->t('Järjestys (@name)', ['@name' => $member['name']]),
          '#title_display' => 'invisible',
          '#delta' => $delta,
          '#default_value' => $index,
          '#attributes' => ['class' => ['board-member-weight']],
        ],
      ];
    }

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $rawMembers = $form_state->getValue('board_members');
    $entries = [];

    if (is_array($rawMembers)) {
      foreach ($rawMembers as $uid => $row) {
        $uidInt = (int) $uid;
        if ($uidInt <= 0 || !is_array($row)) {
          continue;
        }
        $entries[] = [
          'uid' => $uidInt,
          'title' => trim((string) ($row['title'] ?? '')),
          'weight' => (int) ($row['weight'] ?? 0),
        ];
      }
    }

    usort($entries, static function (array $a, array $b): int {
      return $a['weight'] <=> $b['weight'] ?: $a['uid'] <=> $b['uid'];
    });

    $this->config(StaffListService::SETTINGS_CONFIG)
      ->set('board_members', array_values($entries))
      ->save();

    parent::submitForm($form, $form_state);
  }

}
