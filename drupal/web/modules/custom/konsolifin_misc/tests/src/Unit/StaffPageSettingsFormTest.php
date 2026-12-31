<?php

declare(strict_types=1);

namespace Drupal\Tests\konsolifin_misc\Unit;

use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Form\FormState;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\konsolifin_misc\Form\StaffPageSettingsForm;
use Drupal\konsolifin_misc\Service\StaffListService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Unit tests for StaffPageSettingsForm.
 */
#[AllowMockObjectsWithoutExpectations]
class StaffPageSettingsFormTest extends TestCase {

  protected ConfigFactoryInterface $configFactory;
  protected TypedConfigManagerInterface $typedConfigManager;
  protected Config $config;
  protected StaffListService $staffListService;

  protected function setUp(): void {
    parent::setUp();

    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->typedConfigManager = $this->createMock(TypedConfigManagerInterface::class);
    $this->config = new Config(
      StaffListService::SETTINGS_CONFIG,
      $this->createMock(StorageInterface::class),
      $this->createMock(EventDispatcherInterface::class),
      $this->typedConfigManager,
    );

    $this->configFactory->method('get')
      ->with(StaffListService::SETTINGS_CONFIG)
      ->willReturn($this->config);
    $this->configFactory->method('getEditable')
      ->with(StaffListService::SETTINGS_CONFIG)
      ->willReturn($this->config);

    $this->staffListService = $this->createMock(StaffListService::class);

    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')
      ->willReturnCallback(fn($translatable) => $translatable->getUntranslatedString());

    $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
    $urlGenerator->method('generateFromRoute')
      ->willReturnCallback(fn(string $route) => $route === 'konsolifin.staff_list' ? '/toimitus' : '/user');

    $messenger = $this->createMock(MessengerInterface::class);

    $container = new ContainerBuilder();
    $container->set('string_translation', $translation);
    $container->set('config.factory', $this->configFactory);
    $container->set('config.typed', $this->typedConfigManager);
    $container->set('url_generator', $urlGenerator);
    $container->set('messenger', $messenger);
    \Drupal::setContainer($container);
  }

  protected function createForm(): StaffPageSettingsForm {
    return new StaffPageSettingsForm(
      $this->configFactory,
      $this->typedConfigManager,
      $this->staffListService,
    );
  }

  public function testGetFormId(): void {
    $this->assertSame('konsolifin_misc_staff_page_settings', $this->createForm()->getFormId());
  }

  public function testBuildFormRendersDraggableTableWithOrderedBoardMembers(): void {
    $this->staffListService->method('getOrderedBoardMembers')
      ->willReturn([
        [
          'uid' => 5957,
          'name' => 'Joonatan Itkonen',
          'account_name' => 'FleeingNevada',
          'title' => 'Vastaava päätoimittaja',
          'weight' => 0,
        ],
        [
          'uid' => 82,
          'name' => 'Petri Leskinen',
          'account_name' => 'Petri Leskinen',
          'title' => '',
          'weight' => NULL,
        ],
      ]);

    $form = $this->createForm()->buildForm([], new FormState());

    $this->assertSame('table', $form['board_members']['#type']);
    $this->assertNotEmpty($form['board_members']['#tabledrag']);
    $this->assertSame('board-member-weight', $form['board_members']['#tabledrag'][0]['group']);

    // Row 5957: includes username in parentheses since it differs from real name.
    $this->assertArrayHasKey(5957, $form['board_members']);
    $this->assertSame('Joonatan Itkonen (FleeingNevada)', $form['board_members'][5957]['member']['#title']);
    $this->assertSame('Vastaava päätoimittaja', $form['board_members'][5957]['title']['#default_value']);
    $this->assertSame(0, $form['board_members'][5957]['weight']['#default_value']);

    // Row 82: omits duplicate username in parentheses.
    $this->assertArrayHasKey(82, $form['board_members']);
    $this->assertSame('Petri Leskinen', $form['board_members'][82]['member']['#title']);
    $this->assertSame('', $form['board_members'][82]['title']['#default_value']);
    $this->assertSame(1, $form['board_members'][82]['weight']['#default_value']);
  }

  public function testSubmitFormTrimsSortsAndSavesBoardMembers(): void {
    $formObject = $this->createForm();
    $formState = new FormState();
    $formState->setValue('board_members', [
      82 => ['title' => '  Arvostelupäätoimittaja  ', 'weight' => '2'],
      5957 => ['title' => 'Vastaava päätoimittaja', 'weight' => '0'],
      1604 => ['title' => '   ', 'weight' => '1'],
      0 => ['title' => 'Invalid UID', 'weight' => '-1'],
    ]);

    $form = [];
    $formObject->submitForm($form, $formState);

    $saved = $this->config->get('board_members');
    $this->assertSame([
      ['uid' => 5957, 'title' => 'Vastaava päätoimittaja', 'weight' => 0],
      ['uid' => 1604, 'title' => '', 'weight' => 1],
      ['uid' => 82, 'title' => 'Arvostelupäätoimittaja', 'weight' => 2],
    ], $saved);
  }

}
