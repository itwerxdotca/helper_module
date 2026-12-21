<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\Helper;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\helper_module\Attribute\Helper;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Private profiles, contact between mutual followers, owner-only fields.
 *
 * - Profile: on a private account, only the member, admins and the member's
 *   approved followers see the whole profile; everyone else sees only the
 *   fields in OPEN_USER_FIELDS (name, picture, banner, Private account).
 *   An empty Private account counts as private, as on the profile page.
 * - Contact: only between mutual followers, or for admins (decided
 *   December 21), on every account.
 * - Owner-only fields: trip dates, stop dates and stop notes are shown only
 *   to the item's owner and admins, wherever the item is read (pages,
 *   Views, JSON:API, REST).
 *
 * The field rules are field access, so every place that renders or serves
 * a field follows them. Used by helper_module_entity_field_access(),
 * helper_module_preprocess_user() and ContactRouteSubscriber.
 */
#[Helper(
  id: 'profile_privacy',
  label: new TranslatableMarkup('Profile privacy'),
  description: new TranslatableMarkup('Private profiles, contact between mutual followers, owner-only fields.'),
  weight: 50,
)]
class ProfilePrivacyHelper extends HelperBase implements ContainerFactoryPluginInterface {

  /**
   * The member field that makes an account private.
   */
  public const PRIVATE_FIELD = 'field_private_account';

  /**
   * Member fields everyone may see, also on a private account.
   *
   * Every other configurable member field is hidden from people who may not
   * see the whole profile, so new fields stay hidden until added here.
   */
  public const OPEN_USER_FIELDS = [
    'field_user_fullname',
    'user_picture',
    'field_banner_colour',
    'field_banner_image',
    'field_private_account',
  ];

  /**
   * Content fields only the item's owner and admins may see.
   */
  public const OWNER_ONLY_FIELDS = [
    'field_trip_start',
    'field_trip_end',
    'field_stop_date',
    'field_stop_notes',
  ];

  /**
   * Constructs a ProfilePrivacyHelper object.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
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
      $container->get('plugin.manager.helper'),
      $container->get('logger.factory'),
    );
  }

  /**
   * Whether an account is private (an empty setting counts as private).
   */
  public function isPrivate(UserInterface $member): bool {
    if (!$member->hasField(self::PRIVATE_FIELD)) {
      return FALSE;
    }
    $value = $member->get(self::PRIVATE_FIELD)->value;
    return $value === NULL || (bool) $value;
  }

  /**
   * Whether a viewer may see a member's whole profile.
   */
  public function canSeeProfile(UserInterface $member, AccountInterface $viewer): bool {
    if ($viewer->isAuthenticated() && (int) $viewer->id() === (int) $member->id()) {
      return TRUE;
    }
    if ($viewer->hasPermission('administer users') || !$this->isPrivate($member)) {
      return TRUE;
    }
    return $viewer->isAuthenticated() && in_array((int) $member->id(), $this->followingIds((int) $viewer->id()), TRUE);
  }

  /**
   * Whether a viewer may contact a member: mutual followers, or admins.
   */
  public function canContact(UserInterface $member, AccountInterface $viewer): bool {
    if ($viewer->hasPermission('administer users')) {
      return TRUE;
    }
    $viewer_id = (int) $viewer->id();
    $member_id = (int) $member->id();
    if (!$viewer->isAuthenticated() || $viewer_id === $member_id) {
      return FALSE;
    }
    return in_array($member_id, $this->followingIds($viewer_id), TRUE)
      && in_array($viewer_id, $this->followingIds($member_id), TRUE);
  }

  /**
   * Field access for member fields and owner-only fields.
   *
   * Viewing only; editing stays with the forms and permissions. Results vary
   * by viewer and are cleared when the member, the item or a follow changes.
   */
  public function fieldAccess(string $operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    if ($operation !== 'view' || $items === NULL) {
      return AccessResult::neutral();
    }
    $entity = $items->getEntity();
    $name = $field_definition->getName();

    if ($entity instanceof UserInterface) {
      if ($field_definition->getFieldStorageDefinition()->isBaseField() || in_array($name, self::OPEN_USER_FIELDS, TRUE)) {
        return AccessResult::neutral();
      }
      return AccessResult::forbiddenIf(!$this->canSeeProfile($entity, $account))
        ->cachePerUser()
        ->addCacheableDependency($entity)
        ->addCacheTags($this->followTags((int) $entity->id(), (int) $account->id()));
    }

    if ($entity instanceof NodeInterface && in_array($name, self::OWNER_ONLY_FIELDS, TRUE)) {
      $owner = $account->isAuthenticated() && (int) $entity->getOwnerId() === (int) $account->id();
      return AccessResult::forbiddenIf(!$owner && !$account->hasPermission('bypass node access'))
        ->cachePerUser()
        ->addCacheableDependency($entity);
    }

    return AccessResult::neutral();
  }

  /**
   * Cache tags Flag clears when a follow to either account changes.
   *
   * @return string[]
   *   Tags for both accounts (Flagging::getCacheTagsToInvalidate()).
   */
  public function followTags(int ...$uids): array {
    $tags = [];
    foreach ($uids as $uid) {
      if ($uid > 0) {
        $tags[] = 'flagging:' . FollowAccessHelper::FOLLOWING_FLAG . ':user:' . $uid;
      }
    }
    return $tags;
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

}
