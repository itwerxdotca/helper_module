<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\Helper;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\helper_module\Attribute\Helper;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Follows: who may view a follow, and who follows whom.
 *
 * Flag lets only admins view flaggings ('administer flaggings'), and a
 * member can only click a flag on something they may view. A follow
 * request or a follow points at the followed member, who needs the
 * Approve, Decline and Remove buttons on it: that member may view it.
 * Used by helper_module_flagging_access().
 *
 * followerIds() lists an account's approved followers. Used by the
 * "Followers of the owner" picker (FollowersSelection), which Shared with
 * uses on any content type. followingIds() lists the accounts a member
 * follows, for the Followers audience (AudienceHelper).
 *
 * hasPendingRequest() says whether a member is waiting for an account's
 * approval; until then the Follow link is refused (FollowRouteSubscriber),
 * so a second click can't get around it.
 */
#[Helper(
  id: 'follow_access',
  label: new TranslatableMarkup('Follow access'),
  description: new TranslatableMarkup('Lets members view follow requests and follows that point at them, and lists who follows whom.'),
  weight: 30,
)]
class FollowAccessHelper extends HelperBase implements ContainerFactoryPluginInterface {

  /**
   * Flags whose flaggings the followed member may view.
   */
  public const FOLLOW_FLAGS = ['follow_request', 'following'];

  /**
   * The flag of an approved follow.
   */
  public const FOLLOWING_FLAG = 'following';

  /**
   * The flag of a request waiting for approval.
   */
  public const REQUEST_FLAG = 'follow_request';

  /**
   * Followed account IDs per member, for the rest of the request.
   *
   * @var array<int, int[]>
   */
  private static array $following = [];

  /**
   * Constructs a FollowAccessHelper object.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    private readonly EntityTypeManagerInterface $entityTypeManager,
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
    );
  }

  /**
   * Lets a member view a follow request or follow that points at them.
   */
  public function flaggingAccess(EntityInterface $flagging, string $operation, AccountInterface $account): AccessResultInterface {
  if ($operation === 'view'
    && in_array($flagging->bundle(), self::FOLLOW_FLAGS, TRUE)
    && $flagging->get('entity_type')->value === 'user'
    && $account->isAuthenticated()
    && (int) $flagging->get('entity_id')->value === (int) $account->id()) {
    return AccessResult::allowed()->cachePerUser()->addCacheableDependency($flagging);
  }
  return AccessResult::neutral()->cachePerUser()->addCacheableDependency($flagging);
  }

  /**
   * IDs of the members who follow an account (approved follows only).
   *
   * A follow is a "following" flagging on the followed account, made by
   * the follower; a request stays a follow_request flagging until the owner
   * approves it. Members may not read flaggings, so the query skips access
   * checks; it returns only account IDs.
   *
   * @param int $uid
   *   The followed account.
   *
   * @return int[]
   *   Follower account IDs; empty for anonymous or no followers.
   */
  public function followerIds(int $uid): array {
  if ($uid <= 0) {
    return [];
  }
  $rows = $this->entityTypeManager->getStorage('flagging')->getAggregateQuery()
    ->accessCheck(FALSE)
    ->condition('flag_id', self::FOLLOWING_FLAG)
    ->condition('entity_type', 'user')
    ->condition('entity_id', (string) $uid)
    ->groupBy('uid')
    ->execute();
  return array_map(static fn (array $row): int => (int) $row['uid'], $rows);
  }

  /**
   * IDs of the accounts a member follows (approved follows only).
   *
   * The other direction of followerIds(): "following" flaggings the member
   * made. Asked on every content listing for the Followers audience
   * (AudienceHelper::grants()), so it is kept for the rest of the request.
   *
   * @param int $uid
   *   The follower.
   *
   * @return int[]
   *   Followed account IDs; empty for anonymous or no follows.
   */
  public function followingIds(int $uid): array {
  if ($uid <= 0) {
    return [];
  }
  if (!isset(self::$following[$uid])) {
    $rows = $this->entityTypeManager->getStorage('flagging')->getAggregateQuery()
    ->accessCheck(FALSE)
    ->condition('flag_id', self::FOLLOWING_FLAG)
    ->condition('entity_type', 'user')
    ->condition('uid', $uid)
    ->groupBy('entity_id')
    ->execute();
    self::$following[$uid] = array_map(static fn (array $row): int => (int) $row['entity_id'], $rows);
  }
  return self::$following[$uid];
  }

  /**
   * Whether a member's follow request to an account is still waiting.
   *
   * @param int $uid
   *   The member who asked.
   * @param int $followed
   *   The account they asked to follow.
   */
  public function hasPendingRequest(int $uid, int $followed): bool {
    if ($uid <= 0 || $followed <= 0) {
      return FALSE;
    }
    return (bool) $this->entityTypeManager->getStorage('flagging')->getQuery()
      ->accessCheck(FALSE)
      ->condition('flag_id', self::REQUEST_FLAG)
      ->condition('entity_type', 'user')
      ->condition('entity_id', (string) $followed)
      ->condition('uid', $uid)
      ->range(0, 1)
      ->count()
      ->execute();
  }

}
