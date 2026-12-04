<?php

declare(strict_types=1);

namespace Drupal\konsolifin_workflows;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Service for sending Slack notifications on workflow state transitions.
 */
class SlackNotificationService {

  /**
   * KeyValue collection name for storing proofreading Slack thread timestamps.
   */
  public const OIKOLUKU_THREADS_COLLECTION = 'konsolifin_workflows.oikoluku_threads';

  /**
   * The logger channel.
   */
  protected LoggerChannelInterface $logger;

  /**
   * KeyValue store mapping node IDs to their proofreading Slack thread ts.
   */
  protected ?KeyValueStoreInterface $oikolukuThreads = NULL;

  /**
   * Tracks node IDs whose proofreading thread was already notified in the current save.
   *
   * @var array<string, bool>
   */
  protected array $handledOikolukuInCurrentSave = [];

  /**
   * Constructs a SlackNotificationService object.
   */
  public function __construct(
    protected ClientInterface $httpClient,
    protected ConfigFactoryInterface $configFactory,
    LoggerChannelFactoryInterface $loggerFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    ?KeyValueFactoryInterface $keyValueFactory = NULL,
    protected ?AccountInterface $currentUser = NULL,
  ) {
    $this->logger = $loggerFactory->get('konsolifin_workflows');
    if ($keyValueFactory) {
      $this->oikolukuThreads = $keyValueFactory->get(self::OIKOLUKU_THREADS_COLLECTION);
    }
  }

  /**
   * Gets the stored proofreading Slack thread timestamp for a node.
   */
  public function getOikolukuThreadTs(NodeInterface $node): ?string {
    $nid = $node->id();
    if (!$this->oikolukuThreads || $nid === NULL || $nid === '') {
      return NULL;
    }

    $ts = $this->oikolukuThreads->get((string) $nid);
    if (!is_string($ts) || trim($ts) === '') {
      return NULL;
    }

    return trim($ts);
  }

  /**
   * Stores the proofreading Slack thread timestamp for a node.
   */
  public function setOikolukuThreadTs(NodeInterface $node, string $threadTs): void {
    $nid = $node->id();
    $threadTs = trim($threadTs);
    if (!$this->oikolukuThreads || $nid === NULL || $nid === '' || $threadTs === '') {
      return;
    }

    $this->oikolukuThreads->set((string) $nid, $threadTs);
  }

  /**
   * Deletes the stored proofreading Slack thread timestamp for a node.
   */
  public function deleteOikolukuThreadTs(NodeInterface $node): void {
    $nid = $node->id();
    if (!$this->oikolukuThreads || $nid === NULL || $nid === '') {
      return;
    }

    $this->oikolukuThreads->delete((string) $nid);
    unset($this->handledOikolukuInCurrentSave[(string) $nid]);
  }

  /**
   * Resets per-save deduplication state for a node at the start of presave.
   */
  public function resetOikolukuSaveTracking(NodeInterface $node): void {
    $nid = $node->id();
    if ($nid !== NULL && $nid !== '') {
      unset($this->handledOikolukuInCurrentSave[(string) $nid]);
    }
  }

  /**
   * Checks if Slack notifications are globally enabled.
   */
  public function isEnabled(): bool {
    return (bool) $this->configFactory->get('konsolifin_workflows.settings')->get('slack_enabled');
  }

  /**
   * Sends a message to a designated Slack channel or webhook.
   *
   * Supports:
   * 1. Direct Webhook URL passed as $channel.
   * 2. Global Incoming Webhook URL configured in slack_api_token.
   * 3. Bot User OAuth Token (xoxb-...) with #channel or channel ID.
   *
   * @param string $channel
   *   The channel name (#channel), channel ID (C123...), or a Webhook URL.
   * @param string $text
   *   Fallback or plain notification text.
   * @param array $blocks
   *   Optional Slack Block Kit blocks array.
   * @param string|null $threadTs
   *   Optional parent message timestamp to post as a thread reply.
   *
   * @return bool
   *   TRUE if sending succeeded, FALSE otherwise.
   */
  public function sendMessage(string $channel, string $text, array $blocks = [], ?string $threadTs = NULL): bool {
    return $this->postMessage($channel, $text, $blocks, $threadTs)['ok'];
  }

  /**
   * Posts a message to Slack and returns both success status and message ts.
   *
   * @param string $channel
   *   The channel name (#channel), channel ID (C123...), or a Webhook URL.
   * @param string $text
   *   Fallback or plain notification text.
   * @param array $blocks
   *   Optional Slack Block Kit blocks array.
   * @param string|null $threadTs
   *   Optional parent message timestamp to post as a thread reply.
   *
   * @return array{ok: bool, ts: ?string}
   *   Result array containing success boolean and message timestamp if returned.
   */
  protected function postMessage(string $channel, string $text, array $blocks = [], ?string $threadTs = NULL): array {
    if (!$this->isEnabled()) {
      return ['ok' => FALSE, 'ts' => NULL];
    }

    $channel = trim($channel);
    if (empty($channel)) {
      $this->logger->warning('Slack notification skipped: target channel is empty.');
      return ['ok' => FALSE, 'ts' => NULL];
    }

    $tokenOrWebhook = trim((string) $this->configFactory->get('konsolifin_workflows.settings')->get('slack_api_token'));
    $payload = ['text' => $text];
    if (!empty($blocks)) {
      $payload['blocks'] = $blocks;
    }
    if ($threadTs !== NULL && trim($threadTs) !== '') {
      $payload['thread_ts'] = trim($threadTs);
    }

    try {
      // Case 1: The channel string itself is a direct webhook URL.
      if (str_starts_with($channel, 'http://') || str_starts_with($channel, 'https://')) {
        $response = $this->httpClient->request('POST', $channel, [
          'headers' => ['Content-Type' => 'application/json'],
          'json' => $payload,
          'timeout' => 8,
        ]);
        $ok = $response->getStatusCode() >= 200 && $response->getStatusCode() < 300;
        return ['ok' => $ok, 'ts' => NULL];
      }

      // Case 2: The configured API token is an Incoming Webhook URL.
      if (str_starts_with($tokenOrWebhook, 'http://') || str_starts_with($tokenOrWebhook, 'https://')) {
        $payload['channel'] = $channel;
        $response = $this->httpClient->request('POST', $tokenOrWebhook, [
          'headers' => ['Content-Type' => 'application/json'],
          'json' => $payload,
          'timeout' => 8,
        ]);
        $ok = $response->getStatusCode() >= 200 && $response->getStatusCode() < 300;
        return ['ok' => $ok, 'ts' => NULL];
      }

      // Case 3: Bot token calling Slack chat.postMessage API.
      if (empty($tokenOrWebhook)) {
        $this->logger->warning('Slack notification skipped: slack_api_token is not configured.');
        return ['ok' => FALSE, 'ts' => NULL];
      }

      $payload['channel'] = $channel;
      $response = $this->httpClient->request('POST', 'https://slack.com/api/chat.postMessage', [
        'headers' => [
          'Authorization' => 'Bearer ' . $tokenOrWebhook,
          'Content-Type' => 'application/json; charset=utf-8',
        ],
        'json' => $payload,
        'timeout' => 8,
      ]);

      if ($response->getStatusCode() !== 200) {
        $this->logger->error('Slack API returned HTTP status @status', ['@status' => $response->getStatusCode()]);
        return ['ok' => FALSE, 'ts' => NULL];
      }

      $body = (string) $response->getBody();
      $data = json_decode($body, TRUE);
      if (is_array($data) && empty($data['ok'])) {
        $this->logger->error('Slack API error: @error', ['@error' => $data['error'] ?? 'unknown']);
        return ['ok' => FALSE, 'ts' => NULL];
      }

      $ts = (is_array($data) && isset($data['ts']) && is_string($data['ts']) && trim($data['ts']) !== '')
        ? trim($data['ts'])
        : NULL;

      return ['ok' => TRUE, 'ts' => $ts];
    }
    catch (GuzzleException $e) {
      $this->logger->error('Guzzle error while sending Slack message to @channel: @message', [
        '@channel' => $channel,
        '@message' => $e->getMessage(),
      ]);
      return ['ok' => FALSE, 'ts' => NULL];
    }
    catch (\Throwable $e) {
      $this->logger->error('Unexpected error while sending Slack message to @channel: @message', [
        '@channel' => $channel,
        '@message' => $e->getMessage(),
      ]);
      return ['ok' => FALSE, 'ts' => NULL];
    }
  }

  /**
   * Notifies the configured Slack channel that a new draft node was created.
   *
   * Routes news (uutinen) to channel_news_published and other workflow content
   * to channel_other_published. Content types without a workflow field are
   * excluded.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node entity.
   *
   * @return bool
   *   TRUE if notification was sent, FALSE otherwise.
   */
  public function notifyNewDraft(NodeInterface $node): bool {
    $hasWorkflow = $node->hasField(WorkflowPublicationManager::FIELD_GENERAL)
      || $node->hasField(WorkflowPublicationManager::FIELD_NEWS);
    if (!$hasWorkflow) {
      return FALSE;
    }

    $config = $this->configFactory->get('konsolifin_workflows.settings');
    $isNews = ($node->bundle() === 'uutinen') || $node->hasField(WorkflowPublicationManager::FIELD_NEWS);

    $channel = $isNews
      ? trim((string) $config->get('channel_news_published'))
      : trim((string) $config->get('channel_other_published'));

    if (empty($channel)) {
      $this->logger->info('New draft Slack notification skipped: channel is not configured for @type.', [
        '@type' => $isNews ? 'news' : 'other content',
      ]);
      return FALSE;
    }

    $title = $node->getTitle();
    $bundleLabel = $this->getBundleLabel($node);
    $author = $this->formatAuthor($node);
    $viewUrl = $this->getNodeUrl($node, 'canonical');
    $editUrl = $this->getNodeUrl($node, 'edit-form');

    $titleLink = $viewUrl ? "<{$viewUrl}|{$title}>" : $title;
    $text = "✍️ *Uusi luonnos työn alla:* {$titleLink} ({$bundleLabel})\n• *Kirjoittaja:* {$author}";
    if ($editUrl) {
      $text .= "\n• *Toiminto:* <{$editUrl}|Avaa muokkauslomake>";
    }

    $blocks = [
      [
        'type' => 'header',
        'text' => [
          'type' => 'plain_text',
          'text' => '✍️ Uusi luonnos työn alla',
          'emoji' => TRUE,
        ],
      ],
      [
        'type' => 'section',
        'fields' => [
          [
            'type' => 'mrkdwn',
            'text' => "*Otsikko:*\n{$titleLink}",
          ],
          [
            'type' => 'mrkdwn',
            'text' => "*Tyyppi:*\n{$bundleLabel}",
          ],
          [
            'type' => 'mrkdwn',
            'text' => "*Kirjoittaja:*\n{$author}",
          ],
        ],
      ],
    ];

    if ($editUrl) {
      $blocks[] = [
        'type' => 'actions',
        'elements' => [
          [
            'type' => 'button',
            'text' => [
              'type' => 'plain_text',
              'text' => 'Avaa luonnos ✏️',
              'emoji' => TRUE,
            ],
            'url' => $editUrl,
            'action_id' => 'open_draft_edit_form',
          ],
        ],
      ];
    }

    return $this->sendMessage($channel, $text, $blocks);
  }

  /**
   * Notifies the configured proofreading channel that a node moved to Oikoluku.
   *
   * On the first transition to Oikoluku, sends a top-level message and stores
   * its Slack thread timestamp (ts). If a thread already exists for this node,
   * posts a reply in that existing thread instead of starting a new one.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node entity.
   *
   * @return bool
   *   TRUE if notification was sent (or already handled in this save), FALSE otherwise.
   */
  public function notifyOikoluku(NodeInterface $node): bool {
    $nid = $node->id() !== NULL ? (string) $node->id() : '';
    if ($nid !== '' && !empty($this->handledOikolukuInCurrentSave[$nid])) {
      return TRUE;
    }

    if ($this->getOikolukuThreadTs($node) !== NULL) {
      return $this->notifyOikolukuThreadUpdate($node);
    }

    $channel = trim((string) $this->configFactory->get('konsolifin_workflows.settings')->get('channel_oikoluku'));
    if (empty($channel)) {
      $this->logger->info('Oikoluku Slack notification skipped: channel_oikoluku is not configured.');
      return FALSE;
    }

    $title = $node->getTitle();
    $bundleLabel = $this->getBundleLabel($node);
    $author = $this->formatAuthor($node);
    $viewUrl = $this->getNodeUrl($node, 'canonical');
    $editUrl = $this->getNodeUrl($node, 'edit-form');

    $titleLink = $viewUrl ? "<{$viewUrl}|{$title}>" : $title;
    $text = "📝 *Uusi sisältö siirretty oikoluettavaksi:*\n• *Otsikko:* {$titleLink} ({$bundleLabel})\n• *Kirjoittaja:* {$author}";
    if ($editUrl) {
      $text .= "\n• *Toiminto:* <{$editUrl}|Avaa muokkauslomake>";
    }

    $blocks = [
      [
        'type' => 'header',
        'text' => [
          'type' => 'plain_text',
          'text' => '📝 Sisältö odottaa oikolukua',
          'emoji' => TRUE,
        ],
      ],
      [
        'type' => 'section',
        'fields' => [
          [
            'type' => 'mrkdwn',
            'text' => "*Otsikko:*\n{$titleLink}",
          ],
          [
            'type' => 'mrkdwn',
            'text' => "*Tyyppi:*\n{$bundleLabel}",
          ],
          [
            'type' => 'mrkdwn',
            'text' => "*Kirjoittaja:*\n{$author}",
          ],
        ],
      ],
    ];

    if ($editUrl) {
      $blocks[] = [
        'type' => 'actions',
        'elements' => [
          [
            'type' => 'button',
            'text' => [
              'type' => 'plain_text',
              'text' => 'Avaa oikoluettavaksi ✏️',
              'emoji' => TRUE,
            ],
            'url' => $editUrl,
            'action_id' => 'open_edit_form',
          ],
        ],
      ];
    }

    $result = $this->postMessage($channel, $text, $blocks);
    if ($result['ok']) {
      if ($result['ts'] !== NULL) {
        $this->setOikolukuThreadTs($node, $result['ts']);
      }
      elseif ($this->oikolukuThreads !== NULL) {
        $this->logger->info('Oikoluku Slack thread ID was not returned for node @nid; follow-up thread replies require a Slack Bot Token.', [
          '@nid' => $nid !== '' ? $nid : 'unknown',
        ]);
      }

      if ($nid !== '') {
        $this->handledOikolukuInCurrentSave[$nid] = TRUE;
      }
    }

    return $result['ok'];
  }

  /**
   * Sends a follow-up reply to the proofreading Slack thread when a node is saved.
   *
   * Continues posting replies for every save once a node has entered Oikoluku,
   * including after the node has been published.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node entity that was saved.
   *
   * @return bool
   *   TRUE if a thread reply was sent, FALSE otherwise.
   */
  public function notifyOikolukuThreadUpdate(NodeInterface $node): bool {
    $nid = $node->id() !== NULL ? (string) $node->id() : '';
    if ($nid !== '' && !empty($this->handledOikolukuInCurrentSave[$nid])) {
      return FALSE;
    }

    $threadTs = $this->getOikolukuThreadTs($node);
    if ($threadTs === NULL) {
      return FALSE;
    }

    $channel = trim((string) $this->configFactory->get('konsolifin_workflows.settings')->get('channel_oikoluku'));
    if (empty($channel)) {
      $this->logger->info('Oikoluku thread reply skipped: channel_oikoluku is not configured.');
      return FALSE;
    }

    $title = $node->getTitle();
    $editor = $this->formatEditor($node);
    $stateLabel = $this->getWorkflowStateLabel($node);
    $revisionLog = trim((string) $node->getRevisionLogMessage());
    $viewUrl = $this->getNodeUrl($node, 'canonical');
    $editUrl = $this->getNodeUrl($node, 'edit-form');

    $titleLink = $viewUrl ? "<{$viewUrl}|{$title}>" : $title;
    $text = "🔄 *Sisältö tallennettu:* {$titleLink}\n• *Tallentaja:* {$editor}";
    if ($stateLabel !== '') {
      $text .= "\n• *Tila:* {$stateLabel}";
    }
    if ($revisionLog !== '') {
      $text .= "\n• *Muutosloki:* {$revisionLog}";
    }
    if ($editUrl) {
      $text .= "\n• *Toiminto:* <{$editUrl}|Avaa muokkauslomake>";
    }

    $fields = [
      [
        'type' => 'mrkdwn',
        'text' => "*Tallentaja:*\n{$editor}",
      ],
    ];
    if ($stateLabel !== '') {
      $fields[] = [
        'type' => 'mrkdwn',
        'text' => "*Tila:*\n{$stateLabel}",
      ];
    }

    $blocks = [
      [
        'type' => 'section',
        'text' => [
          'type' => 'mrkdwn',
          'text' => "🔄 *Sisältö tallennettu:* {$titleLink}",
        ],
        'fields' => $fields,
      ],
    ];

    if ($revisionLog !== '') {
      $blocks[] = [
        'type' => 'section',
        'text' => [
          'type' => 'mrkdwn',
          'text' => "*Muutosloki:*\n{$revisionLog}",
        ],
      ];
    }

    $actionElements = [];
    if ($viewUrl) {
      $actionElements[] = [
        'type' => 'button',
        'text' => [
          'type' => 'plain_text',
          'text' => 'Näytä sisältö 👀',
          'emoji' => TRUE,
        ],
        'url' => $viewUrl,
        'action_id' => 'view_oikoluku_node',
      ];
    }
    if ($editUrl) {
      $actionElements[] = [
        'type' => 'button',
        'text' => [
          'type' => 'plain_text',
          'text' => 'Muokkaa ✏️',
          'emoji' => TRUE,
        ],
        'url' => $editUrl,
        'action_id' => 'edit_oikoluku_node',
      ];
    }
    if (!empty($actionElements)) {
      $blocks[] = [
        'type' => 'actions',
        'elements' => $actionElements,
      ];
    }

    $result = $this->postMessage($channel, $text, $blocks, $threadTs);
    if ($nid !== '') {
      $this->handledOikolukuInCurrentSave[$nid] = TRUE;
    }

    return $result['ok'];
  }

  /**
   * Notifies the configured Slack channel that a node moved to Published state.
   *
   * Routes news to channel_news_published and other content to channel_other_published.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node entity.
   *
   * @return bool
   *   TRUE if notification was sent, FALSE otherwise.
   */
  public function notifyPublished(NodeInterface $node): bool {
    $config = $this->configFactory->get('konsolifin_workflows.settings');
    $isNews = ($node->bundle() === 'uutinen') || $node->hasField('field_tyonkulku_uutinen');

    $channel = $isNews
      ? trim((string) $config->get('channel_news_published'))
      : trim((string) $config->get('channel_other_published'));

    if (empty($channel)) {
      $this->logger->info('Publication Slack notification skipped: channel is not configured for @type.', [
        '@type' => $isNews ? 'news' : 'other content',
      ]);
      return FALSE;
    }

    $title = $node->getTitle();
    $bundleLabel = $this->getBundleLabel($node);
    $author = $this->formatAuthor($node);
    $canonicalUrl = $this->getNodeUrl($node, 'canonical');

    $titleLink = $canonicalUrl ? "<{$canonicalUrl}|{$title}>" : $title;
    $text = "🚀 *Uusi sisältö julkaistu:* {$titleLink} ({$bundleLabel})\n• *Kirjoittaja:* {$author}";
    if ($canonicalUrl) {
      $text .= "\n• *Linkki:* <{$canonicalUrl}|Lue KonsoliFINissä>";
    }

    $blocks = [
      [
        'type' => 'header',
        'text' => [
          'type' => 'plain_text',
          'text' => '🚀 Uusi sisältö julkaistu!',
          'emoji' => TRUE,
        ],
      ],
      [
        'type' => 'section',
        'fields' => [
          [
            'type' => 'mrkdwn',
            'text' => "*Otsikko:*\n{$titleLink}",
          ],
          [
            'type' => 'mrkdwn',
            'text' => "*Tyyppi:*\n{$bundleLabel}",
          ],
          [
            'type' => 'mrkdwn',
            'text' => "*Kirjoittaja:*\n{$author}",
          ],
        ],
      ],
    ];

    if ($canonicalUrl) {
      $blocks[] = [
        'type' => 'actions',
        'elements' => [
          [
            'type' => 'button',
            'text' => [
              'type' => 'plain_text',
              'text' => 'Lue sisältö 🎮',
              'emoji' => TRUE,
            ],
            'url' => $canonicalUrl,
            'action_id' => 'view_published_node',
          ],
        ],
      ];
    }

    return $this->sendMessage($channel, $text, $blocks);
  }

  /**
   * Helper to format a user entity, tagging Slack ID if present.
   */
  protected function formatUser(UserInterface $user): string {
    if ($user->hasField('field_slack_id') && !$user->get('field_slack_id')->isEmpty()) {
      $field = $user->get('field_slack_id');
      $slackId = trim((string) ($field->value ?? $field->getString()));
      if (!empty($slackId)) {
        return "<@{$slackId}>";
      }
    }

    $displayName = $user->getDisplayName();
    return !empty($displayName) ? $displayName : (string) $user->id();
  }

  /**
   * Helper to format author name, tagging Slack ID if present.
   */
  protected function formatAuthor(NodeInterface $node): string {
    $owner = $node->getOwner();
    if (!$owner) {
      return (string) $node->getOwnerId();
    }

    return $this->formatUser($owner);
  }

  /**
   * Helper to format the editor who saved the node.
   */
  protected function formatEditor(NodeInterface $node): string {
    if ($this->currentUser && $this->currentUser->isAuthenticated()) {
      try {
        $storage = $this->entityTypeManager->getStorage('user');
        if ($storage) {
          $user = $storage->load($this->currentUser->id());
          if ($user instanceof UserInterface) {
            return $this->formatUser($user);
          }
        }
      }
      catch (\Throwable $e) {
      }

      $displayName = $this->currentUser->getDisplayName();
      if (!empty($displayName)) {
        return $displayName;
      }
    }

    $revisionUser = $node->getRevisionUser();
    if ($revisionUser instanceof UserInterface && (int) $revisionUser->id() > 0) {
      return $this->formatUser($revisionUser);
    }

    $owner = $node->getOwner();
    if ($owner instanceof UserInterface && (int) $owner->id() > 0) {
      return $this->formatUser($owner);
    }

    return 'Järjestelmä';
  }

  /**
   * Helper to resolve the human-readable workflow state label of a node.
   */
  protected function getWorkflowStateLabel(NodeInterface $node): string {
    $stateId = '';
    foreach ([WorkflowPublicationManager::FIELD_GENERAL, WorkflowPublicationManager::FIELD_NEWS] as $fieldName) {
      if ($node->hasField($fieldName) && !$node->get($fieldName)->isEmpty()) {
        $field = $node->get($fieldName);
        $stateId = trim((string) ($field->value ?? $field->getString()));
        if ($stateId !== '') {
          break;
        }
      }
    }

    if ($stateId === '') {
      return '';
    }

    try {
      $storage = $this->entityTypeManager->getStorage('workflow_state');
      if ($storage) {
        $stateEntity = $storage->load($stateId);
        if ($stateEntity) {
          return (string) $stateEntity->label();
        }
      }
    }
    catch (\Throwable $e) {
    }

    $fallbackLabels = [
      'yleinen_julkaisuputki_tyon_alla' => 'Työn alla',
      'yleinen_julkaisuputki_oikoluettavana' => 'Oikoluettavana',
      'yleinen_julkaisuputki_julkaisematta' => 'Valmis, ei julkaistu',
      'yleinen_julkaisuputki_julkaistu' => 'Julkaistu',
      'yleinen_julkaisuputki_hylatty' => 'Hylätty',
      'uutisputki_tyon_alla' => 'Työn alla',
      'uutisputki_julkaistu' => 'Julkaistu',
      'uutisputki_hylatty' => 'Hylätty',
    ];

    return $fallbackLabels[$stateId] ?? $stateId;
  }

  /**
   * Helper to resolve bundle label.
   */
  protected function getBundleLabel(NodeInterface $node): string {
    $bundle = $node->bundle();
    try {
      $bundleEntity = $this->entityTypeManager->getStorage('node_type')->load($bundle);
      if ($bundleEntity) {
        return (string) $bundleEntity->label();
      }
    }
    catch (\Exception $e) {
    }
    return ucfirst($bundle);
  }

  /**
   * Helper to get absolute entity URL.
   */
  protected function getNodeUrl(NodeInterface $node, string $rel): string {
    try {
      if ($node->hasLinkTemplate($rel)) {
        return $node->toUrl($rel, ['absolute' => TRUE])->toString();
      }
    }
    catch (\Exception $e) {
    }
    return '';
  }

}
