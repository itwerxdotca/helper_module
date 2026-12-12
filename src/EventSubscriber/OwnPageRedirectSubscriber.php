<?php

declare(strict_types=1);

namespace Drupal\helper_module\EventSubscriber;

use Drupal\Core\Routing\LocalRedirectResponse;
use Drupal\Core\Routing\RouteObjectInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sends a logged-in member from /trips and /bucket-list to their own page.
 *
 * Thin: the rule is in OwnPageRedirectHelper. Runs after routing
 * (Symfony's RouterListener, priority 32) so the route is known, and before
 * Dynamic Page Cache (priority 27) so a cached page is never served instead.
 */
class OwnPageRedirectSubscriber implements EventSubscriberInterface {

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::REQUEST => ['onRequest', 28]];
  }

  /**
   * Redirects when the helper returns the member's own page URL.
   */
  public function onRequest(RequestEvent $event): void {
    if (!$event->isMainRequest()) {
      return;
    }
    try {
      $helper = \Drupal::service('plugin.manager.helper')->createInstance('own_page_redirect');
      if (!method_exists($helper, 'ownPageUrl')) {
        throw new \LogicException('The OwnPageRedirectHelper plugin is missing the required method ownPageUrl.');
      }
      $url = $helper->ownPageUrl($event->getRequest()->attributes->get(RouteObjectInterface::ROUTE_NAME), \Drupal::currentUser());
      if ($url !== NULL) {
        $event->setResponse(new LocalRedirectResponse($url));
      }
    }
    catch (\Exception $e) {
      \Drupal::logger('helper_module')->error('An error occurred while loading the OwnPageRedirectHelper plugin: @message', ['@message' => $e->getMessage()]);
    }
  }

}
