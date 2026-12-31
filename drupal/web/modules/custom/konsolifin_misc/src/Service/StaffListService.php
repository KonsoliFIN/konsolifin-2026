<?php

declare(strict_types=1);

namespace Drupal\konsolifin_misc\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Drupal\user\UserInterface;

/**
 * Builds the editorial staff listing (/toimitus) for Drupal 11.
 */
class StaffListService {

  use StringTranslationTrait;

  /**
   * Image style used for staff portraits.
   */
  public const IMAGE_STYLE = 'teaser_thumbnail';

  /**
   * Role ID for the management team (Johtoryhmä).
   */
  public const BOARD_ROLE_ID = 'johtoryhma';

  /**
   * Configuration object name for /toimitus settings.
   */
  public const SETTINGS_CONFIG = 'konsolifin_misc.staff_page_settings';

  /**
   * Permission required to administer the /toimitus page settings.
   */
  public const ADMIN_PERMISSION = 'administer konsolifin staff page';

  /**
   * Constructs a StaffListService object.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected AccountInterface $currentUser,
    protected UrlGeneratorInterface $urlGenerator,
  ) {}

  /**
   * Returns ordered staff role IDs mapped to their translated display labels.
   *
   * Higher-precedence roles appear first; users with multiple staff roles are
   * shown only in their highest-precedence group.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   */
  public function getRoleGroups(): array {
    return [
      self::BOARD_ROLE_ID => $this->t('Johtoryhmä'),
      'toimitus' => $this->t('Toimitus'),
      'yhteisosisallontuottaja' => $this->t('Yhteisösisällöntuottajat'),
    ];
  }

  /**
   * Returns saved management team settings keyed by user ID.
   *
   * @return array<int, array{title: string, weight: int}>
   *   Map of UID to saved role title and weight.
   */
  public function getBoardMemberSettings(): array {
    $configured = $this->configFactory->get(self::SETTINGS_CONFIG)->get('board_members');
    if (!is_array($configured)) {
      return [];
    }

    $settings = [];
    foreach ($configured as $entry) {
      if (!is_array($entry) || empty($entry['uid'])) {
        continue;
      }
      $uid = (int) $entry['uid'];
      if ($uid <= 0) {
        continue;
      }
      $settings[$uid] = [
        'title' => trim((string) ($entry['title'] ?? '')),
        'weight' => (int) ($entry['weight'] ?? 0),
      ];
    }

    return $settings;
  }

  /**
   * Loads active management team members ordered by config weight then name.
   *
   * Used by the admin settings form so rows appear in the exact display order.
   *
   * @return array<int, array{uid: int, name: string, account_name: string, title: string, weight: ?int}>
   */
  public function getOrderedBoardMembers(): array {
    $userStorage = $this->entityTypeManager->getStorage('user');
    $uids = $userStorage->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', 1)
      ->condition('roles', self::BOARD_ROLE_ID)
      ->execute();

    $validUids = [];
    foreach ($uids as $uid) {
      $uidInt = (int) $uid;
      if ($uidInt > 0) {
        $validUids[] = $uidInt;
      }
    }

    if (empty($validUids)) {
      return [];
    }

    $boardSettings = $this->getBoardMemberSettings();
    /** @var \Drupal\user\UserInterface[] $profiles */
    $profiles = $userStorage->loadMultiple($validUids);
    $members = [];

    foreach ($profiles as $profile) {
      $uid = (int) $profile->id();
      $members[] = [
        'uid' => $uid,
        'name' => $this->getMemberName($profile),
        'account_name' => (string) $profile->getAccountName(),
        'title' => $boardSettings[$uid]['title'] ?? '',
        'weight' => isset($boardSettings[$uid]) ? $boardSettings[$uid]['weight'] : NULL,
      ];
    }

    $this->sortMembers($members, TRUE);

    return $members;
  }

  /**
   * Builds the render array for the /toimitus staff listing page.
   *
   * @return array
   *   A Drupal render array using the 'konsolifin_staff_list' theme hook.
   */
  public function buildStaffList(): array {
    $userStorage = $this->entityTypeManager->getStorage('user');
    $boardSettings = $this->getBoardMemberSettings();
    $groups = [];
    $shownUids = [];
    $cacheTags = [
      'user_list',
      'config:' . self::SETTINGS_CONFIG,
    ];

    foreach ($this->getRoleGroups() as $roleId => $groupLabel) {
      $uids = $userStorage->getQuery()
        ->accessCheck(FALSE)
        ->condition('status', 1)
        ->condition('roles', $roleId)
        ->execute();

      $newUids = [];
      foreach ($uids as $uid) {
        $uidInt = (int) $uid;
        if ($uidInt <= 0 || isset($shownUids[$uidInt])) {
          continue;
        }
        $shownUids[$uidInt] = TRUE;
        $newUids[] = $uidInt;
      }

      if (empty($newUids)) {
        continue;
      }

      /** @var \Drupal\user\UserInterface[] $profiles */
      $profiles = $userStorage->loadMultiple($newUids);
      $members = [];
      $isBoard = ($roleId === self::BOARD_ROLE_ID);

      foreach ($profiles as $profile) {
        $cacheTags = array_merge($cacheTags, $profile->getCacheTags());
        $uid = (int) $profile->id();
        $memberSettings = $isBoard && isset($boardSettings[$uid]) ? $boardSettings[$uid] : NULL;
        $members[] = $this->buildMemberData($profile, $cacheTags, $memberSettings);
      }

      if (empty($members)) {
        continue;
      }

      $this->sortMembers($members, $isBoard);

      // Remove internal sorting weight key before passing to template.
      foreach ($members as &$member) {
        unset($member['weight']);
      }
      unset($member);

      $groups[] = [
        'id' => $roleId,
        'label' => $groupLabel,
        'members' => $members,
      ];
    }

    $adminUrl = NULL;
    if ($this->currentUser->hasPermission(self::ADMIN_PERMISSION)) {
      $adminUrl = $this->urlGenerator->generateFromRoute('konsolifin_misc.staff_page_settings');
    }

    return [
      '#theme' => 'konsolifin_staff_list',
      '#groups' => $groups,
      '#admin_url' => $adminUrl,
      '#attached' => [
        'library' => ['konsolifin_misc/staff-list'],
      ],
      '#cache' => [
        'tags' => array_values(array_unique($cacheTags)),
        'contexts' => ['languages:language_interface', 'user.permissions'],
      ],
    ];
  }

  /**
   * Extracts template data for a single staff member.
   *
   * @param \Drupal\user\UserInterface $profile
   *   The user entity.
   * @param string[] $cacheTags
   *   Cache tags array to append media/file cache tags to.
   * @param array{title: string, weight: int}|null $boardMemberSettings
   *   Optional board member settings (title and sort weight).
   *
   * @return array
   *   Structured member data for the Twig template.
   */
  protected function buildMemberData(UserInterface $profile, array &$cacheTags, ?array $boardMemberSettings = NULL): array {
    $name = $this->getMemberName($profile);
    $url = $profile->toUrl()->toString();

    $picture = NULL;
    if ($profile->hasField('field_kuva') && !$profile->get('field_kuva')->isEmpty()) {
      $media = $profile->get('field_kuva')->entity;
      if ($media instanceof MediaInterface
        && $media->hasField('field_media_image')
        && !$media->get('field_media_image')->isEmpty()) {
        $file = $media->get('field_media_image')->entity;
        if ($file instanceof FileInterface) {
          $picture = [
            '#theme' => 'image_style',
            '#style_name' => self::IMAGE_STYLE,
            '#uri' => $file->getFileUri(),
            '#alt' => $name,
            '#attributes' => [
              'class' => ['staff-card__image'],
              'loading' => 'lazy',
            ],
          ];
          $cacheTags = array_merge($cacheTags, $media->getCacheTags(), $file->getCacheTags());
        }
      }
    }

    $bio = NULL;
    if ($profile->hasField('field_esittely') && !$profile->get('field_esittely')->isEmpty()) {
      $bio = $profile->get('field_esittely')->view([
        'label' => 'hidden',
      ]);
    }

    $social = NULL;
    if ($profile->hasField('field_some_linkit') && !$profile->get('field_some_linkit')->isEmpty()) {
      $social = $profile->get('field_some_linkit')->view('default');
    }

    $roleTitle = ($boardMemberSettings !== NULL && $boardMemberSettings['title'] !== '')
      ? $boardMemberSettings['title']
      : NULL;

    return [
      'uid' => (int) $profile->id(),
      'name' => $name,
      'initials' => $this->getInitials($name),
      'url' => $url,
      'role_title' => $roleTitle,
      'picture' => $picture,
      'bio' => $bio,
      'social' => $social,
      'weight' => $boardMemberSettings !== NULL ? $boardMemberSettings['weight'] : NULL,
    ];
  }

  /**
   * Resolves the display name for a staff member.
   */
  public function getMemberName(UserInterface $profile): string {
    if ($profile->hasField('field_oikea_nimi') && !$profile->get('field_oikea_nimi')->isEmpty()) {
      $realName = trim((string) $profile->get('field_oikea_nimi')->value);
      if ($realName !== '') {
        return $realName;
      }
    }

    $displayName = trim((string) $profile->getDisplayName());
    if ($displayName !== '') {
      return $displayName;
    }

    return (string) $profile->getAccountName();
  }

  /**
   * Builds 1–2 character uppercase initials for placeholder avatars.
   */
  protected function getInitials(string $name): string {
    $parts = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY);
    if (empty($parts)) {
      return '?';
    }
    if (count($parts) === 1) {
      return mb_strtoupper(mb_substr($parts[0], 0, 2, 'UTF-8'), 'UTF-8');
    }
    return mb_strtoupper(
      mb_substr($parts[0], 0, 1, 'UTF-8') . mb_substr($parts[count($parts) - 1], 0, 1, 'UTF-8'),
      'UTF-8'
    );
  }

  /**
   * Sorts staff members by optional configured weight, then alphabetically.
   *
   * @param array<int, array<string, mixed>> $members
   *   Members array sorted in-place.
   * @param bool $useWeight
   *   When TRUE, members with a non-null 'weight' are ordered by weight first,
   *   followed by unweighted members in alphabetical order.
   */
  protected function sortMembers(array &$members, bool $useWeight = FALSE): void {
    $collator = class_exists(\Collator::class) ? new \Collator('fi_FI') : NULL;
    usort($members, static function (array $a, array $b) use ($collator, $useWeight): int {
      if ($useWeight) {
        $aHasWeight = isset($a['weight']) && $a['weight'] !== NULL;
        $bHasWeight = isset($b['weight']) && $b['weight'] !== NULL;

        if ($aHasWeight && $bHasWeight) {
          $weightCmp = $a['weight'] <=> $b['weight'];
          if ($weightCmp !== 0) {
            return $weightCmp;
          }
        }
        elseif ($aHasWeight !== $bHasWeight) {
          return $aHasWeight ? -1 : 1;
        }
      }

      if ($collator !== NULL) {
        $result = $collator->compare($a['name'], $b['name']);
        if ($result !== FALSE) {
          return $result;
        }
      }
      return strcmp(mb_strtolower($a['name'], 'UTF-8'), mb_strtolower($b['name'], 'UTF-8'));
    });
  }

}
