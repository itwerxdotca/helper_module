<?php

declare(strict_types=1);

namespace Drupal\helper_module\Routing;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Routing\RouteSubscriberBase;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\Routing\RouteCollection;

/**
 * Follow: refused while a request to that account waits for approval.
 *
 * Following a private account becomes a request (ECA model
 * tc_follow_request). A second Follow, from a page left open or a saved
 * link, would otherwise stay as a direct follow. Adds an access check to
 * each Flag route that can create a flagging; Flag's own checks still apply,
 * and all must pass. Approving isn't affected: ECA adds that follow without
 * these routes. The rule lives in FollowAccessHelper::hasPendingRequest().
 */
class FollowRouteSubscriber extends RouteSubscriberBase {

  /**
   * Flag's routes that create a flagging.
   */
  private const ROUTES = [
    'flag.action_link_flag',
    'flag.action_link_flag_nojs',
    'flag.confirm_flag',
    'flag.field_entry',
  ];

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    foreach (self::ROUTES as $name) {
      if ($route = $collection->get($name)) {
        $route->setRequirement('_custom_access', static::class . '::access');
      }
    }
  }

  /**
   * Access to flag something; only the Following flag is limited here.
   */
  public function access(AccountInterface $account, RouteMatchInterface $route_match): AccessResultInterface {
    if ($route_match->getRawParameter('flag') !== 'following') {
      return AccessResult::allowed()->addCacheContexts(['route']);
    }
    $helper_manager = \Drupal::service('plugin.manager.helper');
    try {
      $follow_helper = $helper_manager->createInstance('follow_access');
      if (!method_exists($follow_helper, 'hasPendingRequest')) {
        throw new \LogicException('The FollowAccessHelper plugin is missing the required method hasPendingRequest.');
      }
      $pending = $follow_helper->hasPendingRequest((int) $account->id(), (int) $route_match->getRawParameter('entity_id'));
      return AccessResult::allowedIf(!$pending)->setCacheMaxAge(0);
    }
    catch (\Exception $e) {
      \Drupal::logger('helper_module')->error('An error occurred while loading the FollowAccessHelper plugin: @message', [
        '@message' => $e->getMessage(),
      ]);
      // Fail closed: no follow without approval.
      return AccessResult::forbidden()->setCacheMaxAge(0);
    }
  }

}
