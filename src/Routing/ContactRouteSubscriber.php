<?php

declare(strict_types=1);

namespace Drupal\helper_module\Routing;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Routing\RouteSubscriberBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\user\UserInterface;
use Symfony\Component\Routing\RouteCollection;

/**
 * Personal contact form: only between mutual followers (or for admins).
 *
 * Adds a second access check to core's entity.user.contact_form route;
 * core's own check (_access_contact_personal_tab) still applies, and both
 * must pass. The Contact button on the profile (drupal_link with an access
 * check) and the Contact tab follow the same result. The rule lives in
 * ProfilePrivacyHelper::canContact().
 */
class ContactRouteSubscriber extends RouteSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    if ($route = $collection->get('entity.user.contact_form')) {
      $route->setRequirement('_custom_access', static::class . '::access');
    }
  }

  /**
   * Access to a member's contact form.
   */
  public function access(AccountInterface $account, UserInterface $user): AccessResultInterface {
    $helper_manager = \Drupal::service('plugin.manager.helper');
    try {
      $privacy_helper = $helper_manager->createInstance('profile_privacy');
      if (!method_exists($privacy_helper, 'canContact') || !method_exists($privacy_helper, 'followTags')) {
        throw new \LogicException('The ProfilePrivacyHelper plugin is missing the required method canContact or followTags.');
      }
      return AccessResult::allowedIf($privacy_helper->canContact($user, $account))
        ->cachePerUser()
        ->addCacheableDependency($user)
        ->addCacheTags($privacy_helper->followTags((int) $user->id(), (int) $account->id()));
    }
    catch (\Exception $e) {
      \Drupal::logger('helper_module')->error('An error occurred while loading the ProfilePrivacyHelper plugin: @message', [
        '@message' => $e->getMessage(),
      ]);
      // Fail closed: no contact form.
      return AccessResult::forbidden()->cachePerUser();
    }
  }

}
