<?php

declare(strict_types=1);

namespace Drupal\helper_module\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Add to trip and Remove on the Trips page (see TripStopsHelper).
 *
 * POST only, with a CSRF token (helper_module.routing.yml), so a reload, a
 * preload or a service worker never repeats a change. Each sends the
 * member back to their Trips page with a short message.
 */
class TripStopsController extends ControllerBase {

  /**
   * Adds a place to a trip.
   */
  public function add(NodeInterface $node, NodeInterface $place): RedirectResponse {
    $result = $this->helper('addPlace')?->addPlace($node, $place, $this->currentUser());
    $messages = [
      'added' => $this->t('@place added to @trip.', ['@place' => $place->label(), '@trip' => $node->label()]),
      'exists' => $this->t('@place is already on @trip.', ['@place' => $place->label(), '@trip' => $node->label()]),
    ];
    $this->report($result, $messages);
    return $this->backToTrips();
  }

  /**
   * Removes a stop from a trip.
   */
  public function remove(NodeInterface $node, NodeInterface $stop): RedirectResponse {
    $label = $stop->label();
    $result = $this->helper('removeStop')?->removeStop($node, $stop, $this->currentUser());
    $messages = [
      'removed' => $this->t('@place removed from @trip.', ['@place' => $label, '@trip' => $node->label()]),
      'missing' => $this->t('That stop is no longer on @trip.', ['@trip' => $node->label()]),
    ];
    $this->report($result, $messages);
    return $this->backToTrips();
  }

  /**
   * Loads the TripStopsHelper plugin, as the module's hooks do.
   */
  private function helper(string $method): ?object {
    try {
      $helper = \Drupal::service('plugin.manager.helper')->createInstance('trip_stops');
      if (method_exists($helper, $method)) {
        return $helper;
      }
      throw new \LogicException('The TripStopsHelper plugin is missing the required method ' . $method . '.');
    }
    catch (\Exception $e) {
      $this->getLogger('helper_module')->error('An error occurred while loading the TripStopsHelper plugin: @message', ['@message' => $e->getMessage()]);
      return NULL;
    }
  }

  /**
   * Shows the result as a status or warning message.
   */
  private function report(?string $result, array $messages): void {
    if (isset($messages[$result])) {
      $result === array_key_first($messages)
        ? $this->messenger()->addStatus($messages[$result])
        : $this->messenger()->addWarning($messages[$result]);
      return;
    }
    $this->messenger()->addError($result === 'busy'
      ? $this->t('Another change to this trip is saving. Please try again.')
      : $this->t('That change could not be made.'));
  }

  /**
   * The member's Trips page.
   */
  private function backToTrips(): RedirectResponse {
    return $this->redirect('view.tc_trips.page_1', ['user' => $this->currentUser()->id()], [], 303);
  }

}
