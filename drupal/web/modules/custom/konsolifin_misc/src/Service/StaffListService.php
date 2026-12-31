<?php

declare(strict_types=1);

namespace Drupal\konsolifin_misc\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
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
   * Constructs a StaffListService object.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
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
      'johtoryhma' => $this->t('Johtoryhmä'),
      'toimitus' => $this->t('Toimitus'),
      'yhteisosisallontuottaja' => $this->t('Yhteisösisällöntuottajat'),
    ];
  }

  /**
   * Builds the render array for the /toimitus staff listing page.
   *
   * @return array
   *   A Drupal render array using the 'konsolifin_staff_list' theme hook.
   */
  public function buildStaffList(): array {
    $userStorage = $this->entityTypeManager->getStorage('user');
    $groups = [];
    $shownUids = [];
    $cacheTags = ['user_list'];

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

      foreach ($profiles as $profile) {
        $cacheTags = array_merge($cacheTags, $profile->getCacheTags());
        $members[] = $this->buildMemberData($profile, $cacheTags);
      }

      if (empty($members)) {
        continue;
      }

      $this->sortMembers($members);

      $groups[] = [
        'id' => $roleId,
        'label' => $groupLabel,
        'members' => $members,
      ];
    }

    return [
      '#theme' => 'konsolifin_staff_list',
      '#groups' => $groups,
      '#attached' => [
        'library' => ['konsolifin_misc/staff-list'],
      ],
      '#cache' => [
        'tags' => array_values(array_unique($cacheTags)),
        'contexts' => ['languages:language_interface'],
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
   *
   * @return array
   *   Structured member data for the Twig template.
   */
  protected function buildMemberData(UserInterface $profile, array &$cacheTags): array {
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

    return [
      'uid' => (int) $profile->id(),
      'name' => $name,
      'initials' => $this->getInitials($name),
      'url' => $url,
      'picture' => $picture,
      'bio' => $bio,
      'social' => $social,
    ];
  }

  /**
   * Resolves the display name for a staff member.
   */
  protected function getMemberName(UserInterface $profile): string {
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
   * Sorts staff members alphabetically by display name (Finnish locale).
   *
   * @param array<int, array<string, mixed>> $members
   *   Members array sorted in-place.
   */
  protected function sortMembers(array &$members): void {
    $collator = class_exists(\Collator::class) ? new \Collator('fi_FI') : NULL;
    usort($members, static function (array $a, array $b) use ($collator): int {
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
