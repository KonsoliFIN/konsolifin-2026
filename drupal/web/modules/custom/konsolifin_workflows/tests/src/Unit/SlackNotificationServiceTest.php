<?php

declare(strict_types=1);

namespace Drupal\Tests\konsolifin_workflows\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\konsolifin_workflows\SlackNotificationService;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Tests the SlackNotificationService.
 *
 * @coversDefaultClass \Drupal\konsolifin_workflows\SlackNotificationService
 */
#[AllowMockObjectsWithoutExpectations]
class SlackNotificationServiceTest extends TestCase {

  protected ClientInterface $httpClient;
  protected ConfigFactoryInterface $configFactory;
  protected ImmutableConfig $config;
  protected LoggerChannelFactoryInterface $loggerFactory;
  protected LoggerChannelInterface $logger;
  protected EntityTypeManagerInterface $entityTypeManager;
  protected EntityStorageInterface $nodeTypeStorage;

  protected function setUp(): void {
    parent::setUp();

    $this->httpClient = $this->createMock(ClientInterface::class);
    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->config = $this->createMock(ImmutableConfig::class);
    $this->loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $this->logger = $this->createMock(LoggerChannelInterface::class);
    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->nodeTypeStorage = $this->createMock(EntityStorageInterface::class);

    $this->loggerFactory->method('get')->with('konsolifin_workflows')->willReturn($this->logger);
    $this->configFactory->method('get')->with('konsolifin_workflows.settings')->willReturn($this->config);
    $this->entityTypeManager->method('getStorage')->with('node_type')->willReturn($this->nodeTypeStorage);
  }

  /**
   * Helper to configure standard settings.
   */
  protected function configureSettings(array $settings): void {
    $this->config->method('get')->willReturnCallback(function ($key) use ($settings) {
      return $settings[$key] ?? NULL;
    });
  }

  /**
   * Tests when Slack notifications are disabled.
   */
  public function testDisabledByDefaultDoesNotSend(): void {
    $this->configureSettings([
      'slack_enabled' => FALSE,
      'slack_api_token' => 'xoxb-test',
    ]);

    $this->httpClient->expects($this->never())->method('request');

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
    );

    $this->assertFalse($service->isEnabled());
    $this->assertFalse($service->sendMessage('#test', 'Hello world'));
  }

  /**
   * Tests when channel is empty.
   */
  public function testEmptyChannelReturnsFalse(): void {
    $this->configureSettings([
      'slack_enabled' => TRUE,
      'slack_api_token' => 'xoxb-test',
    ]);

    $this->httpClient->expects($this->never())->method('request');

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
    );

    $this->assertFalse($service->sendMessage('', 'Hello world'));
  }

  /**
   * Tests sending message via Bot User OAuth token to Slack API chat.postMessage.
   */
  public function testSendMessageViaBotTokenSuccess(): void {
    $this->configureSettings([
      'slack_enabled' => TRUE,
      'slack_api_token' => 'xoxb-my-bot-token',
    ]);

    $this->httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        'https://slack.com/api/chat.postMessage',
        $this->callback(function ($options) {
          return $options['headers']['Authorization'] === 'Bearer xoxb-my-bot-token'
            && $options['json']['channel'] === '#oikoluku'
            && $options['json']['text'] === 'Test message';
        })
      )
      ->willReturn(new Response(200, [], json_encode(['ok' => TRUE])));

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
    );

    $this->assertTrue($service->sendMessage('#oikoluku', 'Test message'));
  }

  /**
   * Tests sending message when channel is a direct Webhook URL.
   */
  public function testSendMessageViaDirectWebhookUrl(): void {
    $this->configureSettings([
      'slack_enabled' => TRUE,
      'slack_api_token' => '',
    ]);

    $webhookUrl = 'https://hooks.slack.com/services/T00/B00/XXXX';

    $this->httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        $webhookUrl,
        $this->callback(function ($options) {
          return $options['json']['text'] === 'Webhook test';
        })
      )
      ->willReturn(new Response(200, [], 'ok'));

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
    );

    $this->assertTrue($service->sendMessage($webhookUrl, 'Webhook test'));
  }

  /**
   * Tests sending message when token is an Incoming Webhook URL.
   */
  public function testSendMessageViaConfiguredWebhookUrl(): void {
    $webhookUrl = 'https://hooks.slack.com/services/T00/B00/YYYY';
    $this->configureSettings([
      'slack_enabled' => TRUE,
      'slack_api_token' => $webhookUrl,
    ]);

    $this->httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        $webhookUrl,
        $this->callback(function ($options) {
          return $options['json']['channel'] === '#general'
            && $options['json']['text'] === 'Global webhook test';
        })
      )
      ->willReturn(new Response(200, [], 'ok'));

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
    );

    $this->assertTrue($service->sendMessage('#general', 'Global webhook test'));
  }

  /**
   * Tests when Slack API returns ok: false.
   */
  public function testSendMessageSlackApiError(): void {
    $this->configureSettings([
      'slack_enabled' => TRUE,
      'slack_api_token' => 'xoxb-invalid',
    ]);

    $this->httpClient->expects($this->once())
      ->method('request')
      ->with('POST', 'https://slack.com/api/chat.postMessage', $this->anything())
      ->willReturn(new Response(200, [], json_encode(['ok' => FALSE, 'error' => 'channel_not_found'])));

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
    );

    $this->assertFalse($service->sendMessage('#nonexistent', 'Will fail'));
  }

  /**
   * Tests graceful Guzzle exception handling.
   */
  public function testSendMessageGuzzleExceptionHandling(): void {
    $this->configureSettings([
      'slack_enabled' => TRUE,
      'slack_api_token' => 'xoxb-test',
    ]);

    $this->httpClient->expects($this->once())
      ->method('request')
      ->with('POST', 'https://slack.com/api/chat.postMessage', $this->anything())
      ->willThrowException(new ConnectException('Connection timed out', new Request('POST', 'https://slack.com')));

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
    );

    $this->assertFalse($service->sendMessage('#general', 'Network timeout'));
  }

  /**
   * Tests notifyOikoluku formatting, tagging author Slack ID, and sending.
   */
  public function testNotifyOikoluku(): void {
    $this->configureSettings([
      'slack_enabled' => TRUE,
      'slack_api_token' => 'xoxb-test',
      'channel_oikoluku' => '#oikoluku-kanava',
    ]);

    $user = $this->createMock(UserInterface::class);
    $user->method('hasField')->with('field_slack_id')->willReturn(TRUE);
    $slackField = $this->createMock(FieldItemListInterface::class);
    $slackField->method('isEmpty')->willReturn(FALSE);
    $slackField->method('getString')->willReturn('U12345678');
    $user->method('get')->with('field_slack_id')->willReturn($slackField);

    $nodeType = $this->createMock(ConfigEntityInterface::class);
    $nodeType->method('label')->willReturn('Peliarvostelu');
    $this->nodeTypeStorage->method('load')->with('peliarvostelu')->willReturn($nodeType);

    $node = $this->createMock(NodeInterface::class);
    $node->method('getTitle')->willReturn('Zelda: Echoes of Wisdom');
    $node->method('bundle')->willReturn('peliarvostelu');
    $node->method('getOwner')->willReturn($user);
    $node->method('hasLinkTemplate')->willReturn(FALSE);

    $this->httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        'https://slack.com/api/chat.postMessage',
        $this->callback(function ($options) {
          $json = $options['json'];
          return $json['channel'] === '#oikoluku-kanava'
            && str_contains($json['text'], 'Zelda: Echoes of Wisdom')
            && str_contains($json['text'], '<@U12345678>')
            && str_contains($json['text'], 'Peliarvostelu');
        })
      )
      ->willReturn(new Response(200, [], json_encode(['ok' => TRUE])));

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
    );

    $this->assertTrue($service->notifyOikoluku($node));
  }

  /**
   * Tests notifyPublished routing news to news channel.
   */
  public function testNotifyPublishedRoutesNewsToNewsChannel(): void {
    $this->configureSettings([
      'slack_enabled' => TRUE,
      'slack_api_token' => 'xoxb-test',
      'channel_news_published' => '#kf-uutiset',
      'channel_other_published' => '#kf-julkaisut',
    ]);

    $user = $this->createMock(UserInterface::class);
    $user->method('hasField')->with('field_slack_id')->willReturn(FALSE);
    $user->method('getDisplayName')->willReturn('Matti Meikäläinen');

    $node = $this->createMock(NodeInterface::class);
    $node->method('getTitle')->willReturn('Nintendo Direct tulossa');
    $node->method('bundle')->willReturn('uutinen');
    $node->method('hasField')->with('field_tyonkulku_uutinen')->willReturn(TRUE);
    $node->method('getOwner')->willReturn($user);
    $node->method('hasLinkTemplate')->willReturn(FALSE);

    $this->httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        'https://slack.com/api/chat.postMessage',
        $this->callback(function ($options) {
          $json = $options['json'];
          return $json['channel'] === '#kf-uutiset'
            && str_contains($json['text'], 'Nintendo Direct tulossa')
            && str_contains($json['text'], 'Matti Meikäläinen');
        })
      )
      ->willReturn(new Response(200, [], json_encode(['ok' => TRUE])));

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
    );

    $this->assertTrue($service->notifyPublished($node));
  }

  /**
   * Tests notifyPublished routing non-news content to other published channel.
   */
  public function testNotifyPublishedRoutesOtherContentToOtherChannel(): void {
    $this->configureSettings([
      'slack_enabled' => TRUE,
      'slack_api_token' => 'xoxb-test',
      'channel_news_published' => '#kf-uutiset',
      'channel_other_published' => '#kf-julkaisut',
    ]);

    $user = $this->createMock(UserInterface::class);
    $user->method('hasField')->with('field_slack_id')->willReturn(FALSE);
    $user->method('getDisplayName')->willReturn('Maija Meikäläinen');

    $node = $this->createMock(NodeInterface::class);
    $node->method('getTitle')->willReturn('PlayStation 30 vuotta -muistelo');
    $node->method('bundle')->willReturn('artikkeli');
    $node->method('hasField')->with('field_tyonkulku_uutinen')->willReturn(FALSE);
    $node->method('getOwner')->willReturn($user);
    $node->method('hasLinkTemplate')->willReturn(FALSE);

    $this->httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        'https://slack.com/api/chat.postMessage',
        $this->callback(function ($options) {
          $json = $options['json'];
          return $json['channel'] === '#kf-julkaisut'
            && str_contains($json['text'], 'PlayStation 30 vuotta -muistelo')
            && str_contains($json['text'], 'Maija Meikäläinen');
        })
      )
      ->willReturn(new Response(200, [], json_encode(['ok' => TRUE])));

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
    );

    $this->assertTrue($service->notifyPublished($node));
  }

  /**
   * Tests notifyNewDraft routing uutinen to the news channel.
   */
  public function testNotifyNewDraftRoutesNewsToNewsChannel(): void {
    $this->configureSettings([
      'slack_enabled' => TRUE,
      'slack_api_token' => 'xoxb-test',
      'channel_news_published' => '#kf-uutiset',
      'channel_other_published' => '#kf-yleinen',
    ]);

    $user = $this->createMock(UserInterface::class);
    $user->method('hasField')->with('field_slack_id')->willReturn(TRUE);
    $slackField = $this->createMock(FieldItemListInterface::class);
    $slackField->method('isEmpty')->willReturn(FALSE);
    $slackField->method('getString')->willReturn('U99887766');
    $user->method('get')->with('field_slack_id')->willReturn($slackField);

    $nodeType = $this->createMock(ConfigEntityInterface::class);
    $nodeType->method('label')->willReturn('Uutinen');
    $this->nodeTypeStorage->method('load')->with('uutinen')->willReturn($nodeType);

    $node = $this->createMock(NodeInterface::class);
    $node->method('getTitle')->willReturn('GTA VI julkaisupäivä paljastettu');
    $node->method('bundle')->willReturn('uutinen');
    $node->method('hasField')->willReturnMap([
      ['field_tyonkulku', FALSE],
      ['field_tyonkulku_uutinen', TRUE],
    ]);
    $node->method('getOwner')->willReturn($user);
    $node->method('hasLinkTemplate')->willReturn(FALSE);

    $this->httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        'https://slack.com/api/chat.postMessage',
        $this->callback(function ($options) {
          $json = $options['json'];
          return $json['channel'] === '#kf-uutiset'
            && str_contains($json['text'], 'GTA VI julkaisupäivä paljastettu')
            && str_contains($json['text'], '<@U99887766>')
            && str_contains($json['text'], 'Uutinen')
            && $json['blocks'][0]['text']['text'] === '✍️ Uusi luonnos työn alla';
        })
      )
      ->willReturn(new Response(200, [], json_encode(['ok' => TRUE])));

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
    );

    $this->assertTrue($service->notifyNewDraft($node));
  }

  /**
   * Tests notifyNewDraft routing other workflow content types to general channel.
   */
  public function testNotifyNewDraftRoutesOtherContentToGeneralChannel(): void {
    $this->configureSettings([
      'slack_enabled' => TRUE,
      'slack_api_token' => 'xoxb-test',
      'channel_news_published' => '#kf-uutiset',
      'channel_other_published' => '#kf-yleinen',
    ]);

    $user = $this->createMock(UserInterface::class);
    $user->method('hasField')->with('field_slack_id')->willReturn(FALSE);
    $user->method('getDisplayName')->willReturn('Teppo Testaaja');

    $nodeType = $this->createMock(ConfigEntityInterface::class);
    $nodeType->method('label')->willReturn('Peliarvostelu');
    $this->nodeTypeStorage->method('load')->with('peliarvostelu')->willReturn($nodeType);

    $node = $this->createMock(NodeInterface::class);
    $node->method('getTitle')->willReturn('Metroid Prime 4 -arvostelu');
    $node->method('bundle')->willReturn('peliarvostelu');
    $node->method('hasField')->willReturnMap([
      ['field_tyonkulku', TRUE],
      ['field_tyonkulku_uutinen', FALSE],
    ]);
    $node->method('getOwner')->willReturn($user);
    $node->method('hasLinkTemplate')->willReturn(FALSE);

    $this->httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        'https://slack.com/api/chat.postMessage',
        $this->callback(function ($options) {
          $json = $options['json'];
          return $json['channel'] === '#kf-yleinen'
            && str_contains($json['text'], 'Metroid Prime 4 -arvostelu')
            && str_contains($json['text'], 'Teppo Testaaja')
            && str_contains($json['text'], 'Peliarvostelu');
        })
      )
      ->willReturn(new Response(200, [], json_encode(['ok' => TRUE])));

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
    );

    $this->assertTrue($service->notifyNewDraft($node));
  }

  /**
   * Tests notifyNewDraft excludes content types without a workflow field.
   */
  public function testNotifyNewDraftExcludesContentWithoutWorkflow(): void {
    $this->configureSettings([
      'slack_enabled' => TRUE,
      'slack_api_token' => 'xoxb-test',
      'channel_news_published' => '#kf-uutiset',
      'channel_other_published' => '#kf-yleinen',
    ]);

    $node = $this->createMock(NodeInterface::class);
    $node->method('bundle')->willReturn('page');
    $node->method('hasField')->willReturnMap([
      ['field_tyonkulku', FALSE],
      ['field_tyonkulku_uutinen', FALSE],
    ]);

    $this->httpClient->expects($this->never())->method('request');

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
    );

    $this->assertFalse($service->notifyNewDraft($node));
  }

  /**
   * Tests notifyNewDraft skips gracefully when target channel is empty.
   */
  public function testNotifyNewDraftSkipsWhenChannelNotConfigured(): void {
    $this->configureSettings([
      'slack_enabled' => TRUE,
      'slack_api_token' => 'xoxb-test',
      'channel_news_published' => '',
      'channel_other_published' => '',
    ]);

    $node = $this->createMock(NodeInterface::class);
    $node->method('bundle')->willReturn('uutinen');
    $node->method('hasField')->willReturnMap([
      ['field_tyonkulku', FALSE],
      ['field_tyonkulku_uutinen', TRUE],
    ]);

    $this->httpClient->expects($this->never())->method('request');

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
    );

    $this->assertFalse($service->notifyNewDraft($node));
  }

  /**
   * Helper to build an in-memory KeyValueFactory mock for thread storage tests.
   */
  protected function createInMemoryKeyValueFactory(array &$storage): KeyValueFactoryInterface {
    $store = $this->createMock(KeyValueStoreInterface::class);
    $store->method('get')->willReturnCallback(function (string $key, $default = NULL) use (&$storage) {
      return array_key_exists($key, $storage) ? $storage[$key] : $default;
    });
    $store->method('set')->willReturnCallback(function (string $key, $value) use (&$storage): void {
      $storage[$key] = $value;
    });
    $store->method('delete')->willReturnCallback(function (string $key) use (&$storage): void {
      unset($storage[$key]);
    });

    $factory = $this->createMock(KeyValueFactoryInterface::class);
    $factory->method('get')
      ->with(SlackNotificationService::OIKOLUKU_THREADS_COLLECTION)
      ->willReturn($store);

    return $factory;
  }

  /**
   * Tests that first move to Oikoluku sends a top-level message and stores ts.
   */
  public function testNotifyOikolukuStoresThreadTsOnFirstMove(): void {
    $this->configureSettings([
      'slack_enabled' => TRUE,
      'slack_api_token' => 'xoxb-test',
      'channel_oikoluku' => '#oikoluku-kanava',
    ]);

    $storage = [];
    $keyValueFactory = $this->createInMemoryKeyValueFactory($storage);

    $user = $this->createMock(UserInterface::class);
    $user->method('hasField')->with('field_slack_id')->willReturn(FALSE);
    $user->method('getDisplayName')->willReturn('Kirjoittaja');

    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn('42');
    $node->method('getTitle')->willReturn('Ensimmäinen oikoluku');
    $node->method('bundle')->willReturn('article');
    $node->method('getOwner')->willReturn($user);
    $node->method('hasLinkTemplate')->willReturn(FALSE);

    $this->httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        'https://slack.com/api/chat.postMessage',
        $this->callback(function ($options) {
          $json = $options['json'];
          return $json['channel'] === '#oikoluku-kanava'
            && !array_key_exists('thread_ts', $json)
            && str_contains($json['text'], 'Ensimmäinen oikoluku');
        })
      )
      ->willReturn(new Response(200, [], json_encode(['ok' => TRUE, 'ts' => '1733300000.123456'])));

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
      $keyValueFactory,
    );

    $this->assertTrue($service->notifyOikoluku($node));
    $this->assertSame('1733300000.123456', $storage['42'] ?? NULL);
    $this->assertSame('1733300000.123456', $service->getOikolukuThreadTs($node));
  }

  /**
   * Tests that subsequent saves post a thread reply with editor, state, and log.
   */
  public function testNotifyOikolukuThreadUpdateSendsReplyInStoredThread(): void {
    $this->configureSettings([
      'slack_enabled' => TRUE,
      'slack_api_token' => 'xoxb-test',
      'channel_oikoluku' => '#oikoluku-kanava',
    ]);

    $storage = ['42' => '1733300000.123456'];
    $keyValueFactory = $this->createInMemoryKeyValueFactory($storage);

    $editorUser = $this->createMock(UserInterface::class);
    $editorUser->method('hasField')->with('field_slack_id')->willReturn(TRUE);
    $slackField = $this->createMock(FieldItemListInterface::class);
    $slackField->method('isEmpty')->willReturn(FALSE);
    $slackField->method('getString')->willReturn('U_EDITOR');
    $editorUser->method('get')->with('field_slack_id')->willReturn($slackField);

    $userStorage = $this->createMock(EntityStorageInterface::class);
    $userStorage->method('load')->with(7)->willReturn($editorUser);

    $stateEntity = $this->createMock(ConfigEntityInterface::class);
    $stateEntity->method('label')->willReturn('Oikoluettavana');
    $stateStorage = $this->createMock(EntityStorageInterface::class);
    $stateStorage->method('load')->with('yleinen_julkaisuputki_oikoluettavana')->willReturn($stateEntity);

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->willReturnMap([
      ['node_type', $this->nodeTypeStorage],
      ['user', $userStorage],
      ['workflow_state', $stateStorage],
    ]);

    $currentUser = $this->createMock(AccountInterface::class);
    $currentUser->method('isAuthenticated')->willReturn(TRUE);
    $currentUser->method('id')->willReturn(7);

    $workflowField = $this->createMock(FieldItemListInterface::class);
    $workflowField->method('isEmpty')->willReturn(FALSE);
    $workflowField->method('getString')->willReturn('yleinen_julkaisuputki_oikoluettavana');

    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn('42');
    $node->method('getTitle')->willReturn('Zelda-arvostelu');
    $node->method('hasField')->willReturnMap([
      ['field_tyonkulku', TRUE],
      ['field_tyonkulku_uutinen', FALSE],
    ]);
    $node->method('get')->with('field_tyonkulku')->willReturn($workflowField);
    $node->method('getRevisionLogMessage')->willReturn('Korjattu pilkkuvirheitä');
    $node->method('hasLinkTemplate')->willReturn(FALSE);

    $this->httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        'https://slack.com/api/chat.postMessage',
        $this->callback(function ($options) {
          $json = $options['json'];
          return $json['channel'] === '#oikoluku-kanava'
            && $json['thread_ts'] === '1733300000.123456'
            && str_contains($json['text'], 'Zelda-arvostelu')
            && str_contains($json['text'], '<@U_EDITOR>')
            && str_contains($json['text'], 'Oikoluettavana')
            && str_contains($json['text'], 'Korjattu pilkkuvirheitä');
        })
      )
      ->willReturn(new Response(200, [], json_encode(['ok' => TRUE, 'ts' => '1733300099.000001'])));

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $entityTypeManager,
      $keyValueFactory,
      $currentUser,
    );

    $this->assertTrue($service->notifyOikolukuThreadUpdate($node));
    // Original thread ts must remain unchanged.
    $this->assertSame('1733300000.123456', $storage['42']);
  }

  /**
   * Tests that thread replies continue even after the content has been published.
   */
  public function testNotifyOikolukuThreadUpdateContinuesAfterPublishing(): void {
    $this->configureSettings([
      'slack_enabled' => TRUE,
      'slack_api_token' => 'xoxb-test',
      'channel_oikoluku' => '#oikoluku-kanava',
    ]);

    $storage = ['42' => '1733300000.123456'];
    $keyValueFactory = $this->createInMemoryKeyValueFactory($storage);

    $revisionUser = $this->createMock(UserInterface::class);
    $revisionUser->method('id')->willReturn('5');
    $revisionUser->method('hasField')->with('field_slack_id')->willReturn(FALSE);
    $revisionUser->method('getDisplayName')->willReturn('Päätoimittaja');

    $workflowField = $this->createMock(FieldItemListInterface::class);
    $workflowField->method('isEmpty')->willReturn(FALSE);
    $workflowField->method('getString')->willReturn('yleinen_julkaisuputki_julkaistu');

    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn('42');
    $node->method('getTitle')->willReturn('Julkaistu artikkeli');
    $node->method('isPublished')->willReturn(TRUE);
    $node->method('hasField')->willReturnMap([
      ['field_tyonkulku', TRUE],
      ['field_tyonkulku_uutinen', FALSE],
    ]);
    $node->method('get')->with('field_tyonkulku')->willReturn($workflowField);
    $node->method('getRevisionUser')->willReturn($revisionUser);
    $node->method('getRevisionLogMessage')->willReturn('Korjattu kirjoitusvirhe julkaisun jälkeen');
    $node->method('hasLinkTemplate')->willReturn(FALSE);

    $this->httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        'https://slack.com/api/chat.postMessage',
        $this->callback(function ($options) {
          $json = $options['json'];
          return $json['channel'] === '#oikoluku-kanava'
            && $json['thread_ts'] === '1733300000.123456'
            && str_contains($json['text'], 'Päätoimittaja')
            && str_contains($json['text'], 'Julkaistu')
            && str_contains($json['text'], 'Korjattu kirjoitusvirhe julkaisun jälkeen');
        })
      )
      ->willReturn(new Response(200, [], json_encode(['ok' => TRUE])));

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
      $keyValueFactory,
    );

    $this->assertTrue($service->notifyOikolukuThreadUpdate($node));
  }

  /**
   * Tests that saving a node with no stored proofreading thread sends nothing.
   */
  public function testNotifyOikolukuThreadUpdateDoesNothingWithoutStoredThread(): void {
    $this->configureSettings([
      'slack_enabled' => TRUE,
      'slack_api_token' => 'xoxb-test',
      'channel_oikoluku' => '#oikoluku-kanava',
    ]);

    $storage = [];
    $keyValueFactory = $this->createInMemoryKeyValueFactory($storage);

    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn('99');

    $this->httpClient->expects($this->never())->method('request');

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
      $keyValueFactory,
    );

    $this->assertFalse($service->notifyOikolukuThreadUpdate($node));
  }

  /**
   * Tests that moving back to Oikoluku replies to the existing thread instead of starting a new one.
   */
  public function testNotifyOikolukuReusesExistingThreadInsteadOfCreatingNewOne(): void {
    $this->configureSettings([
      'slack_enabled' => TRUE,
      'slack_api_token' => 'xoxb-test',
      'channel_oikoluku' => '#oikoluku-kanava',
    ]);

    $storage = ['42' => '1733300000.123456'];
    $keyValueFactory = $this->createInMemoryKeyValueFactory($storage);

    $owner = $this->createMock(UserInterface::class);
    $owner->method('id')->willReturn('3');
    $owner->method('hasField')->with('field_slack_id')->willReturn(FALSE);
    $owner->method('getDisplayName')->willReturn('Kirjoittaja');

    $workflowField = $this->createMock(FieldItemListInterface::class);
    $workflowField->method('isEmpty')->willReturn(FALSE);
    $workflowField->method('getString')->willReturn('yleinen_julkaisuputki_oikoluettavana');

    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn('42');
    $node->method('getTitle')->willReturn('Palautettu oikolukuun');
    $node->method('hasField')->willReturnMap([
      ['field_tyonkulku', TRUE],
      ['field_tyonkulku_uutinen', FALSE],
    ]);
    $node->method('get')->with('field_tyonkulku')->willReturn($workflowField);
    $node->method('getOwner')->willReturn($owner);
    $node->method('getRevisionLogMessage')->willReturn('');
    $node->method('hasLinkTemplate')->willReturn(FALSE);

    $this->httpClient->expects($this->once())
      ->method('request')
      ->with(
        'POST',
        'https://slack.com/api/chat.postMessage',
        $this->callback(function ($options) {
          return ($options['json']['thread_ts'] ?? NULL) === '1733300000.123456';
        })
      )
      ->willReturn(new Response(200, [], json_encode(['ok' => TRUE, 'ts' => '1733399999.000001'])));

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
      $keyValueFactory,
    );

    $this->assertTrue($service->notifyOikoluku($node));
    $this->assertSame('1733300000.123456', $storage['42']);
  }

  /**
   * Tests per-save deduplication across presave -> update -> post_transition cycles.
   */
  public function testPerSaveDeduplicationAndSubsequentSave(): void {
    $this->configureSettings([
      'slack_enabled' => TRUE,
      'slack_api_token' => 'xoxb-test',
      'channel_oikoluku' => '#oikoluku-kanava',
    ]);

    $storage = [];
    $keyValueFactory = $this->createInMemoryKeyValueFactory($storage);

    $owner = $this->createMock(UserInterface::class);
    $owner->method('id')->willReturn('3');
    $owner->method('hasField')->with('field_slack_id')->willReturn(FALSE);
    $owner->method('getDisplayName')->willReturn('Kirjoittaja');

    $workflowField = $this->createMock(FieldItemListInterface::class);
    $workflowField->method('isEmpty')->willReturn(FALSE);
    $workflowField->method('getString')->willReturn('yleinen_julkaisuputki_oikoluettavana');

    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn('42');
    $node->method('getTitle')->willReturn('Testiartikkeli');
    $node->method('bundle')->willReturn('article');
    $node->method('hasField')->willReturnMap([
      ['field_tyonkulku', TRUE],
      ['field_tyonkulku_uutinen', FALSE],
    ]);
    $node->method('get')->with('field_tyonkulku')->willReturn($workflowField);
    $node->method('getOwner')->willReturn($owner);
    $node->method('getRevisionLogMessage')->willReturn('');
    $node->method('hasLinkTemplate')->willReturn(FALSE);

    $requests = [];
    $this->httpClient->expects($this->exactly(2))
      ->method('request')
      ->willReturnCallback(function ($method, $uri, $options) use (&$requests) {
        $requests[] = $options['json'];
        return new Response(200, [], json_encode(['ok' => TRUE, 'ts' => '1733300000.123456']));
      });

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
      $keyValueFactory,
    );

    // Save 1: Initial move to Oikoluku (presave -> notifyOikoluku -> update in reverse order).
    $service->resetOikolukuSaveTracking($node);
    $this->assertTrue($service->notifyOikoluku($node));
    // Must not send a duplicate reply during the same save.
    $this->assertFalse($service->notifyOikolukuThreadUpdate($node));

    // Save 2: Subsequent save triggers presave reset, then update + post_transition.
    $service->resetOikolukuSaveTracking($node);
    $this->assertTrue($service->notifyOikolukuThreadUpdate($node));
    // If post_transition also calls notifyOikoluku in the same save, no duplicate is sent.
    $this->assertTrue($service->notifyOikoluku($node));

    $this->assertCount(2, $requests);
    $this->assertArrayNotHasKey('thread_ts', $requests[0]);
    $this->assertSame('1733300000.123456', $requests[1]['thread_ts']);
  }

  /**
   * Tests deleting a node cleans up its stored proofreading thread ts.
   */
  public function testDeleteOikolukuThreadTsRemovesStoredEntry(): void {
    $storage = ['42' => '1733300000.123456'];
    $keyValueFactory = $this->createInMemoryKeyValueFactory($storage);

    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn('42');

    $service = new SlackNotificationService(
      $this->httpClient,
      $this->configFactory,
      $this->loggerFactory,
      $this->entityTypeManager,
      $keyValueFactory,
    );

    $service->deleteOikolukuThreadTs($node);
    $this->assertArrayNotHasKey('42', $storage);
    $this->assertNull($service->getOikolukuThreadTs($node));
  }

}
