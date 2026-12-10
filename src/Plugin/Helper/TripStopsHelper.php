<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\Helper;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\helper_module\Attribute\Helper;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Adds places to a member's trip and removes stops from it.
 *
 * Used by TripStopsController (POST routes with a CSRF token, see
 * helper_module.routing.yml), from the Trips page: the Add to trip
 * dropdown on saved places and the Add / Remove buttons in the trips
 * accordion. Each change checks the trip is the member's own; adding
 * refuses a place already on the trip, so a double tap or a repeated
 * request never makes a second stop. A lock per trip stops two requests
 * saving the trip at the same moment.
 *
 * New stops are unpublished until the audience stage (see the working
 * spec); change STOP_STATUS then.
 */
#[Helper(
  id: 'trip_stops',
  label: new TranslatableMarkup('Trip stops'),
  description: new TranslatableMarkup('Adds places to a member\'s trip and removes stops, without duplicates.'),
  weight: 30,
)]
class TripStopsHelper extends HelperBase implements ContainerFactoryPluginInterface {

  /**
   * Content types a stop can point at.
   */
  public const PLACE_TYPES = ['listing', 'point_of_interest'];

  /**
   * Published status of new stops (0 until the audience stage).
   */
  public const STOP_STATUS = 0;

  /**
   * Constructs a TripStopsHelper object.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LockBackendInterface $lock,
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
      $container->get('lock'),
    );
  }

  /**
   * Whether the trip is an itinerary belonging to the account.
   */
  public function ownsTrip(NodeInterface $trip, AccountInterface $account): bool {
    return $trip->bundle() === 'itinerary'
      && $account->isAuthenticated()
      && (int) $trip->getOwnerId() === (int) $account->id();
  }

  /**
   * Adds a place to the trip as a new stop.
   *
   * @return string
   *   'added', 'exists' (already on the trip), 'denied' (not their trip),
   *   'invalid' (not a place) or 'busy' (another change is saving).
   */
  public function addPlace(NodeInterface $trip, NodeInterface $place, AccountInterface $account): string {
    if (!$this->ownsTrip($trip, $account)) {
      return 'denied';
    }
    if (!in_array($place->bundle(), self::PLACE_TYPES, TRUE)) {
      return 'invalid';
    }
    $lock_name = 'helper_module_trip_' . $trip->id();
    if (!$this->lock->acquire($lock_name)) {
      return 'busy';
    }
    try {
      $storage = $this->entityTypeManager->getStorage('node');
      // Read the trip fresh, so a change saved a moment ago counts.
      $storage->resetCache([$trip->id()]);
      $trip = $storage->load($trip->id());
      foreach ($trip->get('field_stops') as $item) {
        if ($item->entity && (int) $item->entity->get('field_place')->target_id === (int) $place->id()) {
          return 'exists';
        }
      }
      $stop = $storage->create([
        'type' => 'itinerary_stop',
        'title' => $place->label(),
        'uid' => $account->id(),
        'status' => self::STOP_STATUS,
        'field_place' => $place->id(),
      ]);
      $stop->save();
      $trip->get('field_stops')->appendItem(['target_id' => $stop->id()]);
      $trip->save();
      return 'added';
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Removes a stop from the trip and deletes it.
   *
   * @return string
   *   'removed', 'missing' (not on this trip), 'denied' or 'busy'.
   */
  public function removeStop(NodeInterface $trip, NodeInterface $stop, AccountInterface $account): string {
    if (!$this->ownsTrip($trip, $account) || $stop->bundle() !== 'itinerary_stop') {
      return 'denied';
    }
    $lock_name = 'helper_module_trip_' . $trip->id();
    if (!$this->lock->acquire($lock_name)) {
      return 'busy';
    }
    try {
      $storage = $this->entityTypeManager->getStorage('node');
      $storage->resetCache([$trip->id()]);
      $trip = $storage->load($trip->id());
      $stops = $trip->get('field_stops');
      $found = FALSE;
      foreach ($stops as $delta => $item) {
        if ((int) $item->target_id === (int) $stop->id()) {
          $stops->removeItem($delta);
          $found = TRUE;
          break;
        }
      }
      if (!$found) {
        return 'missing';
      }
      $trip->save();
      if ((int) $stop->getOwnerId() === (int) $account->id()) {
        $stop->delete();
      }
      return 'removed';
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

}
