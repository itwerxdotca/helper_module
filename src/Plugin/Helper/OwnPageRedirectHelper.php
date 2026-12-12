<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\Helper;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\helper_module\Attribute\Helper;

/**
 * Sends a logged-in member from a shared page to their own account page.
 *
 * /trips and /bucket-list (page_2 of the tc_trips_itineraries and tc_trips
 * Views) are the same pages for whoever is logged in. A logged-in member is
 * sent on to their own copy under their account (page_1,
 * user/{user}/trips and user/{user}/bucket-list). The URL is built from the
 * route, so UserRealNamePathProcessor gives the real-name URL, e.g.
 * /user/ron-mac-quarrie/trips. Visitors who are not logged in stay on the
 * shared page and see its login prompt; after logging in they come back to
 * it and are sent on from there.
 *
 * Used by Drupal\helper_module\EventSubscriber\OwnPageRedirectSubscriber.
 */
#[Helper(
  id: 'own_page_redirect',
  label: new TranslatableMarkup('Own page redirect'),
  description: new TranslatableMarkup('Sends a logged-in member from /trips and /bucket-list to their own account page.'),
  weight: 30,
)]
class OwnPageRedirectHelper extends HelperBase {

  /**
   * Shared page route => the member's own page route (with a {user} part).
   */
  public const OWN_PAGES = [
    'view.tc_trips_itineraries.page_2' => 'view.tc_trips_itineraries.page_1',
    'view.tc_trips.page_2' => 'view.tc_trips.page_1',
  ];

  /**
   * Returns the member's own page URL for a shared page, or NULL.
   *
   * @param string|null $route_name
   *   The route of the current request.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The current user.
   *
   * @return string|null
   *   The URL to redirect to, or NULL when there is nothing to do.
   */
  public function ownPageUrl(?string $route_name, AccountInterface $account): ?string {
    if ($route_name === NULL || !isset(self::OWN_PAGES[$route_name]) || $account->isAnonymous()) {
      return NULL;
    }
    return Url::fromRoute(self::OWN_PAGES[$route_name], ['user' => $account->id()])->toString();
  }

}
