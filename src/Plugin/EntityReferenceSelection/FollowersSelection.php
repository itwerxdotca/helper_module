<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\EntityReferenceSelection;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Entity\Attribute\EntityReferenceSelection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\Plugin\EntityReferenceSelection\UserSelection;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Picks members who follow the item's owner and whom the owner follows.
 *
 * Core's user selection, limited to active members who follow the owner of
 * the item being edited and whom the owner follows back (approved follows
 * both ways: FollowAccessHelper; decided December 21). On a new item, the
 * owner is the current member; core passes an existing item as 'entity' in
 * the selection settings, in the autocomplete widget and when a saved
 * reference is validated, so an admin editing a member's item sees that
 * member's mutual followers. Typed text matches the full name
 * (field_user_fullname) or the username.
 *
 * Any field that points at users can use it ("Mutual followers of the
 * owner" in the field's reference type settings); Shared with is the first.
 * Someone already saved on the item stays valid after either of them stops
 * following.
 */
#[EntityReferenceSelection(
  id: 'helper_module:followers',
  label: new TranslatableMarkup('Mutual followers of the owner'),
  group: 'helper_module',
  weight: 0,
  entity_types: ['user'],
)]
class FollowersSelection extends UserSelection {

  /**
   * The user field that holds a member's full name.
   */
  public const FULL_NAME_FIELD = 'field_user_fullname';

  /**
   * The Helper plugin manager.
   */
  protected PluginManagerInterface $helperManager;

  /**
   * The logger factory.
   */
  protected LoggerChannelFactoryInterface $loggerFactory;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->helperManager = $container->get('plugin.manager.helper');
    $instance->loggerFactory = $container->get('logger.factory');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildEntityQuery($match = NULL, $match_operator = 'CONTAINS') {
    // Core's user query without its username match: active members, no
    // anonymous, role filter if one is set.
    $query = parent::buildEntityQuery(NULL, $match_operator);

    // Only mutual followers of the owner; none at all matches nobody.
    $query->condition('uid', $this->mutualIds($this->ownerId()) ?: [0], 'IN');

    if (isset($match)) {
      $text = $query->orConditionGroup()->condition('name', $match, $match_operator);
      if (isset($this->entityFieldManager->getFieldStorageDefinitions('user')[self::FULL_NAME_FIELD])) {
        $text->condition(self::FULL_NAME_FIELD, $match, $match_operator);
      }
      $query->condition($text);
    }

    return $query;
  }

  /**
   * {@inheritdoc}
   *
   * People already saved on the item stay valid when it is saved again, even
   * if either of them stopped following (decided December 21): they keep
   * access until the owner takes them off. New picks must be mutual.
   */
  public function validateReferenceableEntities(array $ids) {
    $valid = parent::validateReferenceableEntities($ids);
    $kept = array_intersect(array_map('intval', $ids), $this->savedIds());
    return array_values(array_unique(array_merge(array_map('intval', $valid), $kept)));
  }

  /**
   * Members saved on the item in fields that use this picker.
   *
   * @return int[]
   *   Account IDs from the stored item; empty for a new item.
   */
  protected function savedIds(): array {
    $entity = $this->getConfiguration()['entity'] ?? NULL;
    if (!$entity || $entity->isNew()) {
      return [];
    }
    $stored = $this->entityTypeManager->getStorage($entity->getEntityTypeId())->loadUnchanged($entity->id());
    if (!$stored) {
      return [];
    }
    $ids = [];
    foreach ($stored->getFieldDefinitions() as $name => $definition) {
      if ($definition->getType() === 'entity_reference' && $definition->getSetting('handler') === $this->getPluginId()) {
        foreach ($stored->get($name) as $item) {
          $ids[] = (int) $item->target_id;
        }
      }
    }
    return $ids;
  }

  /**
   * The account whose mutual followers may be picked.
   */
  protected function ownerId(): int {
    $entity = $this->getConfiguration()['entity'] ?? NULL;
    if ($entity instanceof EntityOwnerInterface && $entity->getOwnerId()) {
      return (int) $entity->getOwnerId();
    }
    return (int) $this->currentUser->id();
  }

  /**
   * Members who follow an account and whom it follows, from FollowAccessHelper.
   *
   * @return int[]
   *   Account IDs; empty when the helper fails.
   */
  protected function mutualIds(int $uid): array {
    try {
      $follow_helper = $this->helperManager->createInstance('follow_access');
      if (!method_exists($follow_helper, 'followerIds') || !method_exists($follow_helper, 'followingIds')) {
        throw new \LogicException('FollowAccessHelper needs followerIds() and followingIds().');
      }
      return array_values(array_intersect($follow_helper->followerIds($uid), $follow_helper->followingIds($uid)));
    }
    catch (\Throwable $e) {
      $this->loggerFactory->get('helper_module')->error('An error occurred while loading the FollowAccessHelper plugin: @message', [
        '@message' => $e->getMessage(),
      ]);
      return [];
    }
  }

}
