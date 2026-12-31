<?php

declare(strict_types=1);

namespace Drupal\Tests\konsolifin_misc\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\konsolifin_misc\Service\StaffListService;
use Drupal\media\MediaInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Simple test double for Drupal field item lists with property/view access.
 */
class StaffTestFieldItemList {

  public function __construct(
    public mixed $value = NULL,
    public mixed $entity = NULL,
    protected bool $empty = FALSE,
    protected mixed $viewResult = NULL,
  ) {}

  public function isEmpty(): bool {
    return $this->empty;
  }

  public function view(mixed $display = 'default'): array {
    if (is_callable($this->viewResult)) {
      return ($this->viewResult)($display);
    }
    return is_array($this->viewResult) ? $this->viewResult : [];
  }

}

/**
 * Unit tests for StaffListService (/toimitus).
 */
#[AllowMockObjectsWithoutExpectations]
class StaffListServiceTest extends TestCase {

  protected EntityTypeManagerInterface $entityTypeManager;
  protected EntityStorageInterface $userStorage;
  protected ConfigFactoryInterface $configFactory;
  protected ImmutableConfig $settingsConfig;
  protected AccountInterface $currentUser;
  protected UrlGeneratorInterface $urlGenerator;
  protected TranslationInterface $translation;

  /**
   * Board member settings returned by the mocked config object.
   *
   * @var array<int, array<string, mixed>>
   */
  protected array $boardMembersConfig = [];

  /**
   * Whether the mocked current user has staff page admin permission.
   */
  protected bool $hasAdminPermission = FALSE;

  protected StaffListService $service;

  protected function setUp(): void {
    parent::setUp();

    $this->boardMembersConfig = [];
    $this->hasAdminPermission = FALSE;

    $this->translation = $this->createMock(TranslationInterface::class);
    $this->translation->method('translate')
      ->willReturnCallback(fn(string $string, array $args = [], array $options = []) => new TranslatableMarkup($string, $args, $options, $this->translation));
    $this->translation->method('translateString')
      ->willReturnCallback(fn(TranslatableMarkup $markup) => $markup->getUntranslatedString());

    $this->userStorage = $this->createMock(EntityStorageInterface::class);
    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->entityTypeManager->method('getStorage')
      ->with('user')
      ->willReturn($this->userStorage);

    $this->settingsConfig = $this->createMock(ImmutableConfig::class);
    $this->settingsConfig->method('get')
      ->willReturnCallback(fn(string $key) => $key === 'board_members' ? $this->boardMembersConfig : NULL);

    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->configFactory->method('get')
      ->with(StaffListService::SETTINGS_CONFIG)
      ->willReturn($this->settingsConfig);

    $this->currentUser = $this->createMock(AccountInterface::class);
    $this->currentUser->method('hasPermission')
      ->willReturnCallback(fn(string $perm) => $perm === StaffListService::ADMIN_PERMISSION && $this->hasAdminPermission);

    $this->urlGenerator = $this->createMock(UrlGeneratorInterface::class);
    $this->urlGenerator->method('generateFromRoute')
      ->with('konsolifin_misc.staff_page_settings')
      ->willReturn('/admin/config/konsolifin/toimitus');

    $this->service = new StaffListService(
      $this->entityTypeManager,
      $this->configFactory,
      $this->currentUser,
      $this->urlGenerator,
    );
    $this->service->setStringTranslation($this->translation);
  }

  /**
   * Builds a mocked UserInterface with configurable D11 fields.
   */
  protected function createStaffUser(
    int $uid,
    string $accountName,
    ?string $realName = NULL,
    ?string $urlPath = NULL,
    ?string $imageUri = NULL,
    ?int $mediaId = NULL,
    ?int $fileId = NULL,
    ?array $bioRender = NULL,
    ?array $socialRender = NULL,
    ?string $displayName = NULL,
  ): UserInterface {
    $fields = [
      'field_oikea_nimi' => new StaffTestFieldItemList(
        value: $realName,
        empty: $realName === NULL || $realName === '',
      ),
      'field_esittely' => new StaffTestFieldItemList(
        empty: $bioRender === NULL,
        viewResult: $bioRender ?? [],
      ),
      'field_some_linkit' => new StaffTestFieldItemList(
        empty: $socialRender === NULL,
        viewResult: $socialRender ?? [],
      ),
    ];

    if ($imageUri !== NULL) {
      $file = $this->createMock(FileInterface::class);
      $file->method('getFileUri')->willReturn($imageUri);
      $file->method('getCacheTags')->willReturn(['file:' . ($fileId ?? $uid)]);

      $mediaImageField = new StaffTestFieldItemList(entity: $file, empty: FALSE);
      $media = $this->createMock(MediaInterface::class);
      $media->method('hasField')->with('field_media_image')->willReturn(TRUE);
      $media->method('get')->with('field_media_image')->willReturn($mediaImageField);
      $media->method('getCacheTags')->willReturn(['media:' . ($mediaId ?? $uid)]);

      $fields['field_kuva'] = new StaffTestFieldItemList(entity: $media, empty: FALSE);
    }
    else {
      $fields['field_kuva'] = new StaffTestFieldItemList(entity: NULL, empty: TRUE);
    }

    $url = $this->createMock(Url::class);
    $url->method('toString')->willReturn($urlPath ?? '/users/' . $uid);

    $user = $this->createMock(UserInterface::class);
    $user->method('id')->willReturn($uid);
    $user->method('getAccountName')->willReturn($accountName);
    $user->method('getDisplayName')->willReturn($displayName ?? $accountName);
    $user->method('toUrl')->willReturn($url);
    $user->method('getCacheTags')->willReturn(['user:' . $uid]);
    $user->method('hasField')->willReturnCallback(fn(string $name) => isset($fields[$name]));
    $user->method('get')->willReturnCallback(fn(string $name) => $fields[$name]);

    return $user;
  }

  /**
   * Configures mock user entity queries for each role ID.
   *
   * @param array<string, int[]> $uidsByRole
   *   Role ID to array of UIDs.
   * @param array<int, \Drupal\user\UserInterface> $usersById
   *   UID to UserInterface mock.
   */
  protected function configureRoleQueries(array $uidsByRole, array $usersById): void {
    $this->userStorage->method('getQuery')
      ->willReturnCallback(function () use ($uidsByRole) {
        $currentRole = NULL;

        $query = $this->createMock(QueryInterface::class);
        $query->method('accessCheck')->willReturnSelf();
        $query->method('condition')
          ->willReturnCallback(function (string $field, mixed $value) use ($query, &$currentRole) {
            if ($field === 'roles') {
              $currentRole = $value;
            }
            return $query;
          });
        $query->method('execute')
          ->willReturnCallback(function () use ($uidsByRole, &$currentRole) {
            return $uidsByRole[$currentRole] ?? [];
          });

        return $query;
      });

    $this->userStorage->method('loadMultiple')
      ->willReturnCallback(function (array $uids) use ($usersById) {
        $loaded = [];
        foreach ($uids as $uid) {
          if (isset($usersById[$uid])) {
            $loaded[$uid] = $usersById[$uid];
          }
        }
        return $loaded;
      });
  }

  /**
   * Tests role group keys use D11 ASCII role IDs in precedence order.
   */
  public function testGetRoleGroups(): void {
    $groups = $this->service->getRoleGroups();

    $this->assertSame(
      ['johtoryhma', 'toimitus', 'yhteisosisallontuottaja'],
      array_keys($groups),
    );
    $this->assertSame('Johtoryhmä', (string) $groups['johtoryhma']);
    $this->assertSame('Toimitus', (string) $groups['toimitus']);
    $this->assertSame('Yhteisösisällöntuottajat', (string) $groups['yhteisosisallontuottaja']);
  }

  /**
   * Tests active-only filtering, deduplication across roles, sorting, and fields.
   */
  public function testBuildStaffListDeduplicatesSortsAndExtractsFields(): void {
    $this->boardMembersConfig = [
      ['uid' => 82, 'title' => 'Arvostelupäätoimittaja', 'weight' => 0],
      // Setting for a non-board member must not leak onto non-board groups.
      ['uid' => 8, 'title' => 'Should not show on toimitus', 'weight' => 0],
    ];

    $boardUser = $this->createStaffUser(
      uid: 82,
      accountName: 'P33RO',
      realName: 'Petri Leskinen',
      urlPath: '/users/petri-leskinen',
      imageUri: 'public://authors/petri.png',
      mediaId: 11,
      fileId: 101,
      bioRender: ['#markup' => '<p>Arvostelutoimituksen vetäjä.</p>'],
      socialRender: ['#markup' => '<a href="https://bsky.app/profile/p33ro.bsky.social">@p33ro</a>'],
    );
    $editorZ = $this->createStaffUser(
      uid: 215,
      accountName: 'TeRm0z',
      realName: 'Tero Lepistö ',
      urlPath: '/users/tero-lepisto',
      imageUri: NULL,
      bioRender: ['#markup' => '<p>Tero kirjoittaa.</p>'],
      socialRender: NULL,
    );
    $editorA = $this->createStaffUser(
      uid: 8,
      accountName: 'jryi',
      realName: 'Jyri Jokinen',
      urlPath: '/users/jyri-jokinen',
      imageUri: 'public://authors/jyri.png',
      mediaId: 23,
      fileId: 203,
      bioRender: ['#markup' => '<p>Jyri koodaa.</p>'],
      socialRender: ['#markup' => '<div>BlueSky</div>'],
    );
    $communityUser = $this->createStaffUser(
      uid: 999,
      accountName: 'peluri99',
      realName: NULL,
      urlPath: '/users/peluri99',
      imageUri: NULL,
      bioRender: NULL,
      socialRender: NULL,
    );

    $recorded = [];
    $this->userStorage->method('getQuery')
      ->willReturnCallback(function () use (&$recorded) {
        $currentRole = NULL;
        $conditions = [];
        $accessCheck = NULL;

        $query = $this->createMock(QueryInterface::class);
        $query->method('accessCheck')
          ->willReturnCallback(function (bool $value) use ($query, &$accessCheck) {
            $accessCheck = $value;
            return $query;
          });
        $query->method('condition')
          ->willReturnCallback(function (string $field, mixed $value) use ($query, &$currentRole, &$conditions) {
            $conditions[$field] = $value;
            if ($field === 'roles') {
              $currentRole = $value;
            }
            return $query;
          });
        $query->method('execute')
          ->willReturnCallback(function () use (&$currentRole, &$conditions, &$accessCheck, &$recorded) {
            $recorded[$currentRole] = [
              'conditions' => $conditions,
              'accessCheck' => $accessCheck,
            ];
            return match ($currentRole) {
              'johtoryhma' => [82],
              // UID 82 also has 'toimitus' role, must not be duplicated.
              'toimitus' => [215, 82, 8],
              'yhteisosisallontuottaja' => [999],
              default => [],
            };
          });

        return $query;
      });

    $users = [
      82 => $boardUser,
      215 => $editorZ,
      8 => $editorA,
      999 => $communityUser,
    ];
    $this->userStorage->method('loadMultiple')
      ->willReturnCallback(fn(array $uids) => array_intersect_key($users, array_flip($uids)));

    $build = $this->service->buildStaffList();

    // Verify active user filtering & accessCheck on all role queries.
    foreach (['johtoryhma', 'toimitus', 'yhteisosisallontuottaja'] as $role) {
      $this->assertArrayHasKey($role, $recorded);
      $this->assertSame(1, $recorded[$role]['conditions']['status']);
      $this->assertSame($role, $recorded[$role]['conditions']['roles']);
      $this->assertFalse($recorded[$role]['accessCheck']);
    }

    // Verify render array metadata.
    $this->assertSame('konsolifin_staff_list', $build['#theme']);
    $this->assertNull($build['#admin_url']);
    $this->assertContains('konsolifin_misc/staff-list', $build['#attached']['library']);
    $this->assertContains('languages:language_interface', $build['#cache']['contexts']);
    $this->assertContains('user.permissions', $build['#cache']['contexts']);
    $this->assertContains('user_list', $build['#cache']['tags']);
    $this->assertContains('config:konsolifin_misc.staff_page_settings', $build['#cache']['tags']);
    $this->assertContains('user:82', $build['#cache']['tags']);
    $this->assertContains('media:11', $build['#cache']['tags']);
    $this->assertContains('file:101', $build['#cache']['tags']);
    $this->assertContains('user:8', $build['#cache']['tags']);
    $this->assertContains('media:23', $build['#cache']['tags']);
    $this->assertContains('file:203', $build['#cache']['tags']);

    // Verify groups and deduplication.
    $groups = $build['#groups'];
    $this->assertCount(3, $groups);

    // Group 0: Johtoryhmä.
    $this->assertSame('johtoryhma', $groups[0]['id']);
    $this->assertCount(1, $groups[0]['members']);
    $boardMember = $groups[0]['members'][0];
    $this->assertSame(82, $boardMember['uid']);
    $this->assertSame('Petri Leskinen', $boardMember['name']);
    $this->assertSame('Arvostelupäätoimittaja', $boardMember['role_title']);
    $this->assertArrayNotHasKey('weight', $boardMember);
    $this->assertSame('PL', $boardMember['initials']);
    $this->assertSame('/users/petri-leskinen', $boardMember['url']);
    $this->assertSame('image_style', $boardMember['picture']['#theme']);
    $this->assertSame(StaffListService::IMAGE_STYLE, $boardMember['picture']['#style_name']);
    $this->assertSame('public://authors/petri.png', $boardMember['picture']['#uri']);
    $this->assertSame('Petri Leskinen', $boardMember['picture']['#alt']);
    $this->assertSame(['#markup' => '<p>Arvostelutoimituksen vetäjä.</p>'], $boardMember['bio']);
    $this->assertNotNull($boardMember['social']);

    // Group 1: Toimitus (UID 82 excluded; sorted alphabetically; no role_title).
    $this->assertSame('toimitus', $groups[1]['id']);
    $this->assertCount(2, $groups[1]['members']);
    $this->assertSame('Jyri Jokinen', $groups[1]['members'][0]['name']);
    $this->assertNull($groups[1]['members'][0]['role_title']);
    $this->assertSame('Tero Lepistö', $groups[1]['members'][1]['name']);
    $this->assertNull($groups[1]['members'][1]['picture']);
    $this->assertSame('TL', $groups[1]['members'][1]['initials']);
    $this->assertNull($groups[1]['members'][1]['social']);

    // Group 2: Yhteisösisällöntuottajat (falls back to account name, single-word initials).
    $this->assertSame('yhteisosisallontuottaja', $groups[2]['id']);
    $this->assertCount(1, $groups[2]['members']);
    $this->assertSame('peluri99', $groups[2]['members'][0]['name']);
    $this->assertNull($groups[2]['members'][0]['role_title']);
    $this->assertSame('PE', $groups[2]['members'][0]['initials']);
    $this->assertNull($groups[2]['members'][0]['bio']);
  }

  /**
   * Tests management team ordering by configured weight, then alphabetically.
   */
  public function testBoardMembersRespectConfiguredOrderAndTitles(): void {
    // Configure custom order: Petri (weight 0), Joonatan (weight 1), Niko (weight 2).
    // Jaakko is unconfigured, so he should appear after configured members.
    // Aarne is also unconfigured, so he should come before Jaakko alphabetically.
    $this->boardMembersConfig = [
      ['uid' => 1604, 'title' => 'Podcast-päätoimittaja', 'weight' => 2],
      ['uid' => 82, 'title' => 'Arvostelupäätoimittaja', 'weight' => 0],
      ['uid' => 5957, 'title' => '   ', 'weight' => 1],
    ];

    $users = [
      82 => $this->createStaffUser(uid: 82, accountName: 'P33RO', realName: 'Petri Leskinen'),
      83 => $this->createStaffUser(uid: 83, accountName: 'Jaakkimo', realName: 'Jaakko Herranen'),
      1604 => $this->createStaffUser(uid: 1604, accountName: 'Nikender', realName: 'Niko Lähteenmäki'),
      5957 => $this->createStaffUser(uid: 5957, accountName: 'FleeingNevada', realName: 'Joonatan Itkonen'),
      100 => $this->createStaffUser(uid: 100, accountName: 'aarne', realName: 'Aarne Ankkuri'),
    ];

    $this->configureRoleQueries(
      uidsByRole: [
        'johtoryhma' => [83, 1604, 5957, 82, 100],
        'toimitus' => [],
        'yhteisosisallontuottaja' => [],
      ],
      usersById: $users,
    );

    $build = $this->service->buildStaffList();
    $boardMembers = $build['#groups'][0]['members'];

    $this->assertSame(
      [82, 5957, 1604, 100, 83],
      array_column($boardMembers, 'uid'),
    );
    $this->assertSame('Arvostelupäätoimittaja', $boardMembers[0]['role_title']);
    // Whitespace-only title normalizes to NULL.
    $this->assertNull($boardMembers[1]['role_title']);
    $this->assertSame('Podcast-päätoimittaja', $boardMembers[2]['role_title']);
    $this->assertNull($boardMembers[3]['role_title']);
    $this->assertNull($boardMembers[4]['role_title']);

    // Verify getOrderedBoardMembers() returns the same display order for the form.
    $orderedForForm = $this->service->getOrderedBoardMembers();
    $this->assertSame(
      [82, 5957, 1604, 100, 83],
      array_column($orderedForForm, 'uid'),
    );
    $this->assertSame('Arvostelupäätoimittaja', $orderedForForm[0]['title']);
    $this->assertSame(0, $orderedForForm[0]['weight']);
    $this->assertNull($orderedForForm[3]['weight']);
  }

  /**
   * Tests admin shortcut URL is shown when user has staff page permission.
   */
  public function testAdminUrlShownForPermittedUsers(): void {
    $this->hasAdminPermission = TRUE;
    $this->configureRoleQueries(
      uidsByRole: [
        'johtoryhma' => [],
        'toimitus' => [],
        'yhteisosisallontuottaja' => [],
      ],
      usersById: [],
    );

    $build = $this->service->buildStaffList();

    $this->assertSame('/admin/config/konsolifin/toimitus', $build['#admin_url']);
  }

  /**
   * Tests that role groups with no remaining members after deduplication are omitted.
   */
  public function testEmptyGroupsAfterDeduplicationAreOmitted(): void {
    $boardUser = $this->createStaffUser(
      uid: 82,
      accountName: 'P33RO',
      realName: 'Petri Leskinen',
    );

    $this->configureRoleQueries(
      uidsByRole: [
        'johtoryhma' => [82],
        // All 'toimitus' users are already in 'johtoryhma'.
        'toimitus' => [82],
        'yhteisosisallontuottaja' => [],
      ],
      usersById: [82 => $boardUser],
    );

    $build = $this->service->buildStaffList();

    $this->assertCount(1, $build['#groups']);
    $this->assertSame('johtoryhma', $build['#groups'][0]['id']);
  }

  /**
   * Tests graceful empty output when no staff users exist.
   */
  public function testEmptyStaffList(): void {
    $this->configureRoleQueries(
      uidsByRole: [
        'johtoryhma' => [],
        'toimitus' => [],
        'yhteisosisallontuottaja' => [],
      ],
      usersById: [],
    );

    $build = $this->service->buildStaffList();

    $this->assertSame('konsolifin_staff_list', $build['#theme']);
    $this->assertSame([], $build['#groups']);
    $this->assertSame(['user_list', 'config:konsolifin_misc.staff_page_settings'], $build['#cache']['tags']);
  }

}
