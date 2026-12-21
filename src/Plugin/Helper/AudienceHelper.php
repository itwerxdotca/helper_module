<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\Helper;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\helper_module\Attribute\Helper;
use Drupal\node\NodeGrantDatabaseStorageInterface;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Audience: who may view an item, chosen by its owner (Instagram style).
 *
 * Any content type with field_audience takes part: Only me (the owner),
 * Followers (approved followers of the owner), Specific people (the
 * members in field_shared_with) or Public (everyone). A child type takes
 * its parent's audience (CHILDREN: a stop follows the trip that lists it).
 * Written as node access records, viewing only; editing and deleting stay
 * with permissions. Content types that do not take part get no records, so
 * core's default applies (published means everyone may view).
 *
 * The owner always sees their item. An unpublished item, or a child with no
 * parent yet, is the owner's only. Specific people keep access after they
 * stop following, until the owner takes them off (decided December 21).
 *
 * Used by helper_module_node_access_records(), helper_module_node_grants()
 * and helper_module_node_update(); isPublic() by IndexNowPublishedHelper.
 * A later "Group members" audience lets the item through here and leaves
 * the rest to Group.
 */
#[Helper(
  id: 'audience',
  label: new TranslatableMarkup('Audience'),
  description: new TranslatableMarkup('Who may view items with an Audience field, and the child items that follow them.'),
  weight: 40,
)]
class AudienceHelper extends HelperBase implements ContainerFactoryPluginInterface {

  /**
   * The field that holds the audience.
   */
  public const AUDIENCE_FIELD = 'field_audience';

  /**
   * The field that holds the Specific people.
   */
  public const SHARED_FIELD = 'field_shared_with';

  /**
   * Child types that take their parent's audience.
   *
   * Child type => [parent type, the parent's field that lists the children].
   */
  public const CHILDREN = [
    'itinerary_stop' => ['itinerary', 'field_stops'],
  ];

  /**
   * Grant realms: owner, followers of the owner, specific people, everyone.
   */
  public const REALM_OWNER = 'tc_audience_owner';
  public const REALM_FOLLOWERS = 'tc_audience_followers';
  public const REALM_SHARED = 'tc_audience_shared';
  public const REALM_PUBLIC = 'tc_audience_public';

  /**
   * Constructs an AudienceHelper object.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly NodeGrantDatabaseStorageInterface $grantStorage,
    private readonly PluginManagerInterface $helperManager,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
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
      $container->get('node.grant_storage'),
      $container->get('plugin.manager.helper'),
      $container->get('logger.factory'),
    );
  }

  /**
   * Whether a node takes part: it has an audience, or follows a parent.
   */
  public function takesPart(NodeInterface $node): bool {
  return $node->hasField(self::AUDIENCE_FIELD) || isset(self::CHILDREN[$node->bundle()]);
  }

  /**
   * Node access records for a node (hook_node_access_records()).
   *
   * @return array[]
   *   Records; empty for nodes that do not take part (core's default).
   */
  public function records(NodeInterface $node): array {
  if (!$this->takesPart($node)) {
    return [];
  }
  $source = $node->hasField(self::AUDIENCE_FIELD) ? $node : NULL;
  try {
    $source ??= $this->parentOf($node);
    $owner = (int) ($source ?? $node)->getOwnerId();
    $records = [$this->record(self::REALM_OWNER, $owner)];
    if ($source === NULL || !$node->isPublished() || !$source->isPublished()) {
    return $records;
    }
    switch ($source->get(self::AUDIENCE_FIELD)->value) {
    case 'public':
      $records[] = $this->record(self::REALM_PUBLIC, 0);
      break;

    case 'followers':
      $records[] = $this->record(self::REALM_FOLLOWERS, $owner);
      break;

    case 'specific':
      foreach ($this->sharedIds($source) as $uid) {
      $records[] = $this->record(self::REALM_SHARED, $uid);
      }
      break;

    // Only me, or no value: the owner's only.
    }
    return $records;
  }
  catch (\Throwable $e) {
    // Fail closed: the owner's only.
    $this->loggerFactory->get('helper_module')->error('Audience records for node @nid failed: @message', [
    '@nid' => $node->id(),
    '@message' => $e->getMessage(),
    ]);
    return [$this->record(self::REALM_OWNER, (int) $node->getOwnerId())];
  }
  }

  /**
   * Whether visitors may view a node.
   *
   * A node that does not take part: when published. One that does: when it
   * and its audience source are published and the audience is Public. Used
   * to keep other items out of IndexNow (IndexNowPublishedHelper).
   */
  public function isPublic(NodeInterface $node): bool {
  if (!$node->isPublished()) {
    return FALSE;
  }
  if (!$this->takesPart($node)) {
    return TRUE;
  }
  $source = $node->hasField(self::AUDIENCE_FIELD) ? $node : $this->parentOf($node);
  return $source !== NULL && $source->isPublished() && $source->get(self::AUDIENCE_FIELD)->value === 'public';
  }

  /**
   * Grants a member holds (hook_node_grants()).
   *
   * @return array<string, int[]>
   *   Realm => grant IDs; viewing only.
   */
  public function grants(AccountInterface $account, string $operation): array {
  if ($operation !== 'view') {
    return [];
  }
  $grants = [self::REALM_PUBLIC => [0]];
  if ($account->isAuthenticated()) {
    $uid = (int) $account->id();
    $grants[self::REALM_OWNER] = [$uid];
    $grants[self::REALM_SHARED] = [$uid];
    $following = $this->followingIds($uid);
    if ($following) {
    $grants[self::REALM_FOLLOWERS] = $following;
    }
  }
  return $grants;
  }

  /**
   * Rewrites the children's records when a parent's audience changes.
   *
   * Called after a parent is saved (hook_node_update()): a change of audience,
   * Specific people, owner, published status or children list reaches every
   * child, so a stop always shows to the same people as its trip.
   */
  public function syncChildren(NodeInterface $parent): void {
  $fields = $this->childFields($parent->bundle());
  if (!$fields) {
    return;
  }
  $original = $parent->getOriginal();
  if ($original instanceof NodeInterface) {
    $changed = FALSE;
    foreach (array_merge([self::AUDIENCE_FIELD, self::SHARED_FIELD, 'uid', 'status'], $fields) as $name) {
    if ($parent->hasField($name) && !$parent->get($name)->equals($original->get($name))) {
      $changed = TRUE;
      break;
    }
    }
    if (!$changed) {
    return;
    }
  }
  $handler = $this->entityTypeManager->getAccessControlHandler('node');
  foreach ($fields as $name) {
    foreach ($parent->get($name)->referencedEntities() as $child) {
    if ($child instanceof NodeInterface) {
      $this->grantStorage->write($child, $handler->acquireGrants($child));
    }
    }
  }
  }

  /**
   * The parent a child takes its audience from, if any.
   */
  protected function parentOf(NodeInterface $child): ?NodeInterface {
  [$parent_type, $field] = self::CHILDREN[$child->bundle()] ?? [NULL, NULL];
  if ($parent_type === NULL || $child->isNew()) {
    return NULL;
  }
  $storage = $this->entityTypeManager->getStorage('node');
  $ids = $storage->getQuery()
    ->accessCheck(FALSE)
    ->condition('type', $parent_type)
    ->condition($field, $child->id())
    ->range(0, 1)
    ->execute();
  $parent = $ids ? $storage->load(reset($ids)) : NULL;
  return $parent instanceof NodeInterface && $parent->hasField(self::AUDIENCE_FIELD) ? $parent : NULL;
  }

  /**
   * The parent's fields that list its children.
   *
   * @return string[]
   *   Field names; empty when the type has no children.
   */
  protected function childFields(string $parent_type): array {
  $fields = [];
  foreach (self::CHILDREN as [$type, $field]) {
    if ($type === $parent_type) {
    $fields[] = $field;
    }
  }
  return $fields;
  }

  /**
   * The Specific people on an item.
   *
   * @return int[]
   *   Account IDs.
   */
  protected function sharedIds(NodeInterface $node): array {
  if (!$node->hasField(self::SHARED_FIELD)) {
    return [];
  }
  $ids = [];
  foreach ($node->get(self::SHARED_FIELD) as $item) {
    if ($item->target_id) {
    $ids[] = (int) $item->target_id;
    }
  }
  return array_values(array_unique($ids));
  }

  /**
   * Accounts a member follows, from FollowAccessHelper.
   *
   * @return int[]
   *   Followed account IDs; empty when the helper fails.
   */
  protected function followingIds(int $uid): array {
  try {
    $follow_helper = $this->helperManager->createInstance('follow_access');
    if (!method_exists($follow_helper, 'followingIds')) {
    throw new \LogicException('FollowAccessHelper has no followingIds() method.');
    }
    return $follow_helper->followingIds($uid);
  }
  catch (\Throwable $e) {
    $this->loggerFactory->get('helper_module')->error('An error occurred while loading the FollowAccessHelper plugin: @message', [
    '@message' => $e->getMessage(),
    ]);
    return [];
  }
  }

  /**
   * One view-only record.
   */
  protected function record(string $realm, int $gid): array {
  return [
    'realm' => $realm,
    'gid' => $gid,
    'grant_view' => 1,
    'grant_update' => 0,
    'grant_delete' => 0,
  ];
  }

}
