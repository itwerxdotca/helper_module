<?php

declare(strict_types=1);

namespace Drupal\helper_module\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Add to trip (places and towns), Remove and stop order on the Trips page
 * (TripStopsHelper).
 *
 * POST only, with a CSRF token (helper_module.routing.yml), so a reload, a
 * preload or a service worker never repeats a change. Each sends the
 * member back to their Trips page with a short message. Adding takes the
 * item off the bucket list and removing puts it back (TripStopsHelper), so
 * the messages say so. A new order that can't be saved leaves an error for
 * the reload that follows (js/trip-stops.js).
 */
class TripStopsController extends ControllerBase {

  /**
   * Adds a place to a trip.
   */
  public function add(NodeInterface $node, NodeInterface $place): RedirectResponse {
    $result = $this->helper('addPlace')?->addPlace($node, $place, $this->currentUser());
    $messages = [
      'added' => $this->t('@place moved from your bucket list to @trip.', ['@place' => $place->label(), '@trip' => $node->label()]),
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
      'removed' => $this->t('@place removed from @trip and put back on your bucket list.', ['@place' => $label, '@trip' => $node->label()]),
      'missing' => $this->t('That stop is no longer on @trip.', ['@trip' => $node->label()]),
    ];
    $this->report($result, $messages);
    return $this->backToTrips();
  }

  /**
   * Adds a town to a trip.
   */
  public function addTown(NodeInterface $node, TermInterface $taxonomy_term): RedirectResponse {
    $result = $this->helper('addTown')?->addTown($node, $taxonomy_term, $this->currentUser());
    $messages = [
      'added' => $this->t('@town moved from your bucket list to @trip.', ['@town' => $taxonomy_term->label(), '@trip' => $node->label()]),
      'exists' => $this->t('@town is already on @trip.', ['@town' => $taxonomy_term->label(), '@trip' => $node->label()]),
    ];
    $this->report($result, $messages);
    return $this->backToTrips();
  }

  /**
   * Removes a town, and its places, from a trip.
   */
  public function removeTown(NodeInterface $node, TermInterface $taxonomy_term): RedirectResponse {
    $result = $this->helper('removeTown')?->removeTown($node, $taxonomy_term, $this->currentUser());
    $messages = [
      'removed' => $this->t('@town and its places removed from @trip and put back on your bucket list.', ['@town' => $taxonomy_term->label(), '@trip' => $node->label()]),
      'missing' => $this->t('@town is no longer on @trip.', ['@town' => $taxonomy_term->label(), '@trip' => $node->label()]),
    ];
    $this->report($result, $messages);
    return $this->backToTrips();
  }

  /**
   * Saves the stops' new order after a drag (js/trip-stops.js).
   *
   * Expects JSON {"stops": [ids in their new order]} and answers JSON
   * {"status": "saved"|"mismatch"|"denied"|"busy"|"error"}. When the order
   * isn't saved, the page reloads to show the saved order, with an error
   * message saying so.
   */
  public function order(Request $request, NodeInterface $node): JsonResponse {
    $data = json_decode((string) $request->getContent(), TRUE);
    $stops = is_array($data['stops'] ?? NULL) ? $data['stops'] : NULL;
    if ($stops === NULL) {
      $this->orderNotSaved();
      return new JsonResponse(['status' => 'error'], 400);
    }
    $result = $this->helper('reorderStops')?->reorderStops($node, $stops, $this->currentUser()) ?? 'error';
    if ($result !== 'saved') {
      $this->orderNotSaved();
    }
    return new JsonResponse(['status' => $result], $result === 'saved' ? 200 : 409);
  }

  /**
   * The message shown after the reload when a new order wasn't saved.
   */
  private function orderNotSaved(): void {
    $this->messenger()->addError($this->t("Your new order couldn't be saved. This is the saved order."));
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
   * The member's Trips page (a form's ?destination, such as the Bucket
   * list page, takes precedence: Drupal's redirect handling uses it).
   */
  private function backToTrips(): RedirectResponse {
    return $this->redirect('view.tc_trips_itineraries.page_1', ['user' => $this->currentUser()->id()], [], 303);
  }

}
