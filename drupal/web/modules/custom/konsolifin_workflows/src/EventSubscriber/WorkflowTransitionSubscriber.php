<?php

declare(strict_types=1);

namespace Drupal\konsolifin_workflows\EventSubscriber;

use Drupal\node\NodeInterface;
use Drupal\konsolifin_workflows\SlackNotificationService;
use Drupal\workflow\Event\WorkflowEvents;
use Drupal\workflow\Event\WorkflowTransitionEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Reacts to workflow state transitions and dispatches Slack notifications.
 */
class WorkflowTransitionSubscriber implements EventSubscriberInterface {

  /**
   * Creation state for general workflow.
   */
  public const STATE_GENERAL_CREATION = 'yleinen_julkaisuputki_creation';

  /**
   * Draft (work in progress) state for general workflow.
   */
  public const STATE_GENERAL_DRAFT = 'yleinen_julkaisuputki_tyon_alla';

  /**
   * Creation state for news workflow.
   */
  public const STATE_NEWS_CREATION = 'uutisputki_creation';

  /**
   * Draft (work in progress) state for news workflow.
   */
  public const STATE_NEWS_DRAFT = 'uutisputki_tyon_alla';

  /**
   * Target state for Oikoluku (proofreading).
   */
  public const STATE_OIKOLUETTAVANA = 'yleinen_julkaisuputki_oikoluettavana';

  /**
   * Target state for published general workflow.
   */
  public const STATE_GENERAL_PUBLISHED = 'yleinen_julkaisuputki_julkaistu';

  /**
   * Target state for published news workflow.
   */
  public const STATE_NEWS_PUBLISHED = 'uutisputki_julkaistu';

  /**
   * Constructs a WorkflowTransitionSubscriber object.
   */
  public function __construct(
    protected SlackNotificationService $slackNotificationService,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      WorkflowEvents::POST_TRANSITION => ['onPostTransition', 0],
    ];
  }

  /**
   * Responds to post-transition events.
   *
   * @param \Drupal\workflow\Event\WorkflowTransitionEvent $event
   *   The workflow transition event.
   */
  public function onPostTransition(WorkflowTransitionEvent $event): void {
    $transition = $event->getTransition();
    if (!$transition) {
      return;
    }

    // Ignore transitions that are merely scheduled for the future.
    if ($transition->isScheduled()) {
      return;
    }

    $entity = $transition->getTargetEntity();
    if (!$entity instanceof NodeInterface) {
      return;
    }

    $fromSid = $transition->getFromSid();
    $toSid = $transition->getToSid();

    // Only react when an actual state change has taken place.
    if ($fromSid === $toSid) {
      return;
    }

    // Trigger 1: New draft node created (Creation -> Työn alla).
    if (
      ($fromSid === self::STATE_GENERAL_CREATION && $toSid === self::STATE_GENERAL_DRAFT)
      || ($fromSid === self::STATE_NEWS_CREATION && $toSid === self::STATE_NEWS_DRAFT)
    ) {
      $this->slackNotificationService->notifyNewDraft($entity);
      return;
    }

    // Trigger 2: Moved to Oikoluku (yleinen_julkaisuputki_oikoluettavana).
    if ($toSid === self::STATE_OIKOLUETTAVANA) {
      $this->slackNotificationService->notifyOikoluku($entity);
      return;
    }

    // Trigger 3: Moved to a published state (yleinen_julkaisuputki_julkaistu or uutisputki_julkaistu).
    if ($toSid === self::STATE_GENERAL_PUBLISHED || $toSid === self::STATE_NEWS_PUBLISHED) {
      $this->slackNotificationService->notifyPublished($entity);
    }
  }

}
