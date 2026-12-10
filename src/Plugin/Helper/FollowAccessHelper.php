<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\Helper;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\helper_module\Attribute\Helper;

/**
 * Follow requests and follows the followed member may view.
 *
 * Flag lets only admins view flaggings ('administer flaggings'), and a
 * member can only click a flag on something they may view. A follow
 * request or a follow points at the followed member, who needs the
 * Approve, Decline and Remove buttons on it: that member may view it.
 * Used by helper_module_flagging_access().
 */
#[Helper(
  id: 'follow_access',
  label: new TranslatableMarkup('Follow access'),
  description: new TranslatableMarkup('Lets members view follow requests and follows that point at them.'),
  weight: 30,
)]
class FollowAccessHelper extends HelperBase {

  /**
   * Flags whose flaggings the followed member may view.
   */
  public const FOLLOW_FLAGS = ['follow_request', 'following'];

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

}