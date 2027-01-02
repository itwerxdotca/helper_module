<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\Helper;

use Drupal\Component\Utility\Unicode;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldConfigInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\danse\Entity\EventInterface;
use Drupal\danse\Entity\NotificationInterface;
use Drupal\danse\Service as DanseService;
use Drupal\danse_generic\Service as GenericService;
use Drupal\helper_module\Attribute\Helper;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Notifications: who gets one, and when it is created.
 *
 * An ECA model reports something with DANSE's "New DANSE event with
 * arbitrary data" action, data read as YAML:
 * - type: the kind of notification, e.g. follow_request.
 * - to: the account ID to notify, or a list of them.
 * - actor: the account ID of the member who did it.
 * - url: the site path the notification opens, e.g. /user/39/follow-requests.
 * Nothing here depends on a content type, so any event can use it.
 *
 * recipients() leaves out the actor and every member who opted out: of all
 * notifications (field_notifications), of this type (field_notify_TYPE) or
 * of this actor (the mute_notifications flag). An empty switch counts as on,
 * so members who never saved the form are notified. Used by the
 * MemberInEvent recipient plugin.
 *
 * createNow() makes the notifications as the event is saved; DANSE itself
 * waits for cron. Used by helper_module_danse_event_insert().
 *
 * open() and markAllSeen() are for the member reading them: used by
 * NotificationController.
 *
 * itemSaved() reports sharing: who was added to or taken off an item's
 * Shared with, and changes to a shared item. Any content type with the
 * Audience and Shared with fields (AudienceHelper) takes part. Changes to
 * owner-only fields (dates, notes: ProfilePrivacyHelper) report nothing.
 * Used by helper_module_node_insert() and helper_module_node_update().
 *
 * alterAccountForm() sets up the switches on the Account form: used by
 * helper_module_form_user_form_alter(). Only the member and admins may see
 * them (isSwitch(), used by ProfilePrivacyHelper::fieldAccess()).
 */
#[Helper(
  id: 'notifications',
  label: new TranslatableMarkup('Notifications'),
  description: new TranslatableMarkup('Picks who gets a notification, following each member\'s opt-outs, and creates it right away, opens it and clears the count.'),
  weight: 60,
)]
class NotificationHelper extends HelperBase implements ContainerFactoryPluginInterface {

  /**
   * The account switch for all notifications.
   */
  public const ALL_FIELD = 'field_notifications';

  /**
   * Start of the account switch for one type; the type follows.
   */
  public const TYPE_FIELD_PREFIX = 'field_notify_';

  /**
   * The flag a member puts on a member they want no notifications from.
   */
  public const MUTE_FLAG = 'mute_notifications';

  /**
   * Constructs a NotificationHelper object.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ?DanseService $danse,
    private readonly ?GenericService $generic,
    private readonly AccountProxyInterface $currentUser,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('danse.service', ContainerInterface::NULL_ON_INVALID_REFERENCE),
      $container->get('danse_generic', ContainerInterface::NULL_ON_INVALID_REFERENCE),
      $container->get('current_user'),
    );
  }

  /**
   * The members to notify, after their opt-outs.
   *
   * @param mixed $data
   *   The data of the DANSE event: type, to and actor.
   *
   * @return int[]
   *   Account IDs; empty when the data names nobody.
   */
  public function recipients(mixed $data): array {
    if (!is_array($data) || empty($data['to']) || empty($data['type']) || !is_string($data['type'])) {
      return [];
    }
    $actor = is_numeric($data['actor'] ?? NULL) ? (int) $data['actor'] : 0;
    $uids = array_map('intval', array_filter((array) $data['to'], 'is_numeric'));
    $uids = array_unique(array_filter($uids, static fn (int $uid): bool => $uid > 0 && $uid !== $actor));
    if (!$uids) {
      return [];
    }

    $muted = $this->mutedBy($actor, $uids);
    $recipients = [];
    foreach ($this->entityTypeManager->getStorage('user')->loadMultiple($uids) as $account) {
      $uid = (int) $account->id();
      if ($account instanceof UserInterface
        && $this->isOn($account, self::ALL_FIELD)
        && $this->isOn($account, self::TYPE_FIELD_PREFIX . $data['type'])
        && !in_array($uid, $muted, TRUE)) {
        $recipients[] = $uid;
      }
    }
    return $recipients;
  }

  /**
   * Creates the notifications of new DANSE events without waiting for cron.
   */
  public function createNow(): void {
    $this->danse?->createNotifications();
  }

  /**
   * Marks a member's own notification as seen and says where it leads.
   *
   * @param int $id
   *   The notification ID.
   * @param int $uid
   *   The member opening it.
   *
   * @return string|null
   *   A path on this site, or NULL when it isn't this member's notification.
   */
  public function open(int $id, int $uid): ?string {
    $notification = $uid > 0 ? $this->entityTypeManager->getStorage('danse_notification')->load($id) : NULL;
    if (!$notification instanceof NotificationInterface || $notification->uid() !== $uid) {
      return NULL;
    }
    $notification->markSeen();

    $event = $notification->get('event')->entity;
    $payload = $event instanceof EventInterface ? $event->getPayload() : NULL;
    $data = $payload ? ($payload->prepareArray()['data'] ?? NULL) : NULL;
    $url = is_array($data) ? ($data['url'] ?? NULL) : NULL;
    // Only a path on this site: one leading slash, no backslash.
    if (is_string($url) && preg_match('#^/(?![/\\\\])[^\\\\\s]*$#', $url)) {
      return $url;
    }
    return '/user/' . $uid . '/notifications';
  }

  /**
   * Marks all of a member's notifications as seen, which clears the count.
   */
  public function markAllSeen(int $uid): void {
    if ($uid <= 0) {
      return;
    }
    $notifications = $this->entityTypeManager->getStorage('danse_notification')->loadByProperties([
      'uid' => $uid,
      'seen' => 0,
    ]);
    foreach ($notifications as $notification) {
      if ($notification instanceof NotificationInterface) {
        $notification->markSeen();
      }
    }
  }

  /**
   * Reports sharing changes after an item is saved.
   *
   * Someone taken off is told only when they can't see the item any more:
   * making it public takes nobody's access away.
   */
  public function itemSaved(NodeInterface $item): void {
    $actor = $this->entityTypeManager->getStorage('user')->load($this->currentUser->id());
    // Nobody to name (cron, drush): report nothing.
    if (!$this->generic || !$actor instanceof UserInterface || $actor->isAnonymous()) {
      return;
    }
    $original = $item->getOriginal();
    $before = $original instanceof NodeInterface ? $this->sharedWith($original) : [];
    $now = $this->sharedWith($item);
    if (!$before && !$now) {
      return;
    }

    $added = array_values(array_diff($now, $before));
    $stayed = array_values(array_intersect($now, $before));
    $gone = [];
    $left = array_diff($before, $now);
    if ($left) {
      $this->entityTypeManager->getAccessControlHandler('node')->resetCache();
      foreach ($this->entityTypeManager->getStorage('user')->loadMultiple($left) as $account) {
        if (!$item->access('view', $account)) {
          $gone[] = (int) $account->id();
        }
      }
    }

    $who = $actor->getDisplayName();
    $title = $item->label();
    $url = '/node/' . $item->id();
    $by = (int) $actor->id();
    $this->report('shared', "$who shared “{$title}” with you", $added, $by, $url);
    foreach ($gone as $uid) {
      $this->report('shared', "$who stopped sharing “{$title}” with you", [$uid], $by, "/user/$uid/shared-with-me");
    }
    if (!$stayed) {
      return;
    }
    foreach ($this->entityTypeManager->getStorage('user')->loadMultiple([...$added, ...$gone]) as $account) {
      $name = $account->getDisplayName();
      $text = in_array((int) $account->id(), $added, TRUE) ? "$who added $name to “{$title}”" : "$who removed $name from “{$title}”";
      $this->report('shared_changed', $text, $stayed, $by, $url, (int) $account->id());
    }
    if ($original instanceof NodeInterface && $this->contentChanged($item, $original)) {
      $this->report('shared_changed', "$who updated “{$title}”", $stayed, $by, $url);
    }
  }

  /**
   * Creates one DANSE event for these members.
   *
   * DANSE merges events with the same data until they are read or emailed,
   * so $about keeps "added Ann" and "added Bob" apart.
   */
  private function report(string $type, string $text, array $to, int $actor, string $url, int $about = 0): void {
    if ($to) {
      sort($to);
      $this->generic?->createDanseEvent($type, Unicode::truncate($text, 255, TRUE, TRUE), [
        'type' => $type,
        'to' => $to,
        'actor' => $actor,
        'url' => $url,
        'about' => $about,
      ]);
    }
  }

  /**
   * The members an item is shared with now; none unless Specific people.
   *
   * @return int[]
   *   Account IDs.
   */
  private function sharedWith(NodeInterface $item): array {
    if (!$item->isPublished()
      || !$item->hasField(AudienceHelper::AUDIENCE_FIELD)
      || !$item->hasField(AudienceHelper::SHARED_FIELD)
      || $item->get(AudienceHelper::AUDIENCE_FIELD)->value !== 'specific') {
      return [];
    }
    $uids = array_map('intval', array_column($item->get(AudienceHelper::SHARED_FIELD)->getValue(), 'target_id'));
    return array_values(array_unique(array_filter($uids)));
  }

  /**
   * Whether the title or a field the others may see changed.
   *
   * A check-in's Verified changes only when the member tries again at the
   * place, so a notice about it would tell others when that was.
   */
  private function contentChanged(NodeInterface $item, NodeInterface $original): bool {
    if ($item->label() !== $original->label()) {
      return TRUE;
    }
    $skip = [
      AudienceHelper::AUDIENCE_FIELD,
      AudienceHelper::SHARED_FIELD,
      'field_check_in_verified',
      ...ProfilePrivacyHelper::OWNER_ONLY_FIELDS,
    ];
    foreach ($item->getFieldDefinitions() as $name => $definition) {
      if ($definition instanceof FieldConfigInterface
        && !in_array($name, $skip, TRUE)
        && !$item->get($name)->equals($original->get($name))) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether a member field is one of the notification switches.
   */
  public static function isSwitch(string $field): bool {
    return $field === self::ALL_FIELD || str_starts_with($field, self::TYPE_FIELD_PREFIX);
  }

  /**
   * The notification switches on the Account form.
   *
   * - A switch that was never saved shows on: it counts as on (isOn()), but
   *   core's checkbox shows an empty value as off (BooleanCheckboxWidget),
   *   so saving the form would turn everything off.
   * - With All notifications off, the switches per type are hidden; they
   *   keep their settings.
   */
  public function alterAccountForm(array &$form, FormStateInterface $form_state): void {
    $form_object = $form_state->getFormObject();
    $member = $form_object instanceof EntityFormInterface ? $form_object->getEntity() : NULL;
    if (!$member instanceof UserInterface) {
      return;
    }
    foreach (array_keys($member->getFieldDefinitions()) as $name) {
      // BooleanCheckboxWidget handles its own values (multiple_values: TRUE),
      // so the checkbox sits at widget/value, with no delta.
      if (!self::isSwitch($name) || !isset($form[$name]['widget']['value'])) {
        continue;
      }
      if ($member->get($name)->isEmpty()) {
        $form[$name]['widget']['value']['#default_value'] = TRUE;
      }
      if ($name !== self::ALL_FIELD && isset($form[self::ALL_FIELD]['widget']['value'])) {
        $form[$name]['#states']['visible'][':input[name="' . self::ALL_FIELD . '[value]"]'] = ['checked' => TRUE];
      }
    }
  }

  /**
   * Whether a member's switch is on; missing or empty counts as on.
   */
  private function isOn(UserInterface $account, string $field): bool {
    if (!$account->hasField($field) || $account->get($field)->isEmpty()) {
      return TRUE;
    }
    return (bool) $account->get($field)->value;
  }

  /**
   * Which of these members muted the actor.
   *
   * Members may not read flaggings, so the query skips access checks; it
   * returns only account IDs.
   *
   * @param int $actor
   *   The member who did it; 0 when unknown.
   * @param int[] $uids
   *   The members to check.
   *
   * @return int[]
   *   The account IDs that muted the actor.
   */
  private function mutedBy(int $actor, array $uids): array {
    if ($actor <= 0) {
      return [];
    }
    $rows = $this->entityTypeManager->getStorage('flagging')->getAggregateQuery()
      ->accessCheck(FALSE)
      ->condition('flag_id', self::MUTE_FLAG)
      ->condition('entity_type', 'user')
      ->condition('entity_id', (string) $actor)
      ->condition('uid', $uids, 'IN')
      ->groupBy('uid')
      ->execute();
    return array_map(static fn (array $row): int => (int) $row['uid'], $rows);
  }

}
