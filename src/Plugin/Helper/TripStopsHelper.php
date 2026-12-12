<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\Helper;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\flag\FlagServiceInterface;
use Drupal\helper_module\Attribute\Helper;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Adds places and towns to a member's trip, removes stops and saves order.
 *
 * Used by TripStopsController (POST routes with a CSRF token, see
 * helper_module.routing.yml), from the Trips page: the Add to trip
 * dropdown on saved places, the Add / Remove buttons in the trips
 * accordion, and dragging stops into a new order (js/trip-stops.js). Each change checks the trip is the member's own; adding
 * refuses a place already on the trip, so a double tap or a repeated
 * request never makes a second stop. A lock per trip stops two requests
 * saving the trip at the same moment.
 *
 * A stop points at a place (field_place: listing or point of interest) or
 * a town (field_town: canadian_towns term). The Trips page groups a trip's
 * stops by town. New stops take their trip's published status (stops
 * follow their trip).
 *
 * Bucket list and trips don't overlap: adding a place or town to a trip
 * takes it off the member's bucket list (flags bucket_list /
 * bucket_list_town), and removing it from a trip puts it back.
 */
#[Helper(
  id: 'trip_stops',
  label: new TranslatableMarkup('Trip stops'),
  description: new TranslatableMarkup('Adds places and towns to a member\'s trip (moving them off the bucket list), removes stops (back onto it) and saves their order.'),
  weight: 30,
)]
class TripStopsHelper extends HelperBase implements ContainerFactoryPluginInterface {

  /**
   * Content types a stop can point at.
   */
  public const PLACE_TYPES = ['listing', 'point_of_interest'];

  /**
   * Vocabulary a town stop can point at.
   */
  public const TOWN_VOCABULARY = 'canadian_towns';

  /**
   * Constructs a TripStopsHelper object.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LockBackendInterface $lock,
    private readonly FlagServiceInterface $flagService,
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
      $container->get('flag'),
    );
  }

  /**
   * Puts an item on, or takes it off, the member's bucket list.
   *
   * Places use the bucket_list flag, towns bucket_list_town. Does nothing
   * when the item is already where it should be.
   */
  public function setOnBucketList(ContentEntityInterface $item, AccountInterface $account, bool $saved): void {
    $flag_id = $item->getEntityTypeId() === 'taxonomy_term' ? 'bucket_list_town' : 'bucket_list';
    $flag = $this->flagService->getFlagById($flag_id);
    if (!$flag) {
      return;
    }
    $flagged = (bool) $this->flagService->getFlagging($flag, $item, $account);
    if ($saved && !$flagged) {
      $this->flagService->flag($flag, $item, $account);
    }
    elseif (!$saved && $flagged) {
      $this->flagService->unflag($flag, $item, $account);
    }
  }

  /**
   * The place or town a stop points at.
   */
  public function stopItem(NodeInterface $stop): ?ContentEntityInterface {
    if ($stop->hasField('field_town') && $stop->get('field_town')->entity) {
      return $stop->get('field_town')->entity;
    }
    return $stop->hasField('field_place') ? $stop->get('field_place')->entity : NULL;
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
        'status' => $trip->isPublished() ? 1 : 0,
        'field_place' => $place->id(),
      ]);
      $stop->save();
      $trip->get('field_stops')->appendItem(['target_id' => $stop->id()]);
      $trip->save();
      $this->setOnBucketList($place, $account, FALSE);
      return 'added';
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Adds a town to the trip as a new stop.
   *
   * @return string
   *   'added', 'exists', 'denied', 'invalid' or 'busy', as addPlace().
   */
  public function addTown(NodeInterface $trip, TermInterface $town, AccountInterface $account): string {
    if (!$this->ownsTrip($trip, $account)) {
      return 'denied';
    }
    if ($town->bundle() !== self::TOWN_VOCABULARY) {
      return 'invalid';
    }
    $lock_name = 'helper_module_trip_' . $trip->id();
    if (!$this->lock->acquire($lock_name)) {
      return 'busy';
    }
    try {
      $storage = $this->entityTypeManager->getStorage('node');
      $storage->resetCache([$trip->id()]);
      $trip = $storage->load($trip->id());
      foreach ($trip->get('field_stops') as $item) {
        if ($item->entity && $item->entity->hasField('field_town') && (int) $item->entity->get('field_town')->target_id === (int) $town->id()) {
          return 'exists';
        }
      }
      $stop = $storage->create([
        'type' => 'itinerary_stop',
        'title' => $town->label(),
        'uid' => $account->id(),
        'status' => $trip->isPublished() ? 1 : 0,
        'field_town' => $town->id(),
      ]);
      $stop->save();
      $trip->get('field_stops')->appendItem(['target_id' => $stop->id()]);
      $trip->save();
      $this->setOnBucketList($town, $account, FALSE);
      return 'added';
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * The town a stop belongs to: its own town, or its place's town.
   */
  public function stopTownId(NodeInterface $stop): ?int {
    if ($stop->hasField('field_town') && !$stop->get('field_town')->isEmpty()) {
      return (int) $stop->get('field_town')->target_id;
    }
    $place = $stop->hasField('field_place') ? $stop->get('field_place')->entity : NULL;
    if ($place && $place->hasField('field_canadian_towns') && !$place->get('field_canadian_towns')->isEmpty()) {
      return (int) $place->get('field_canadian_towns')->target_id;
    }
    return NULL;
  }

  /**
   * Removes a town and every stop in it from the trip, and deletes them.
   *
   * @return string
   *   'removed', 'missing' (nothing in that town), 'denied' or 'busy'.
   */
  public function removeTown(NodeInterface $trip, TermInterface $town, AccountInterface $account): string {
    if (!$this->ownsTrip($trip, $account)) {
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
      $keep = [];
      $gone = [];
      foreach ($trip->get('field_stops') as $item) {
        $stop = $item->entity;
        if ($stop && $this->stopTownId($stop) === (int) $town->id()) {
          $gone[] = $stop;
        }
        else {
          $keep[] = ['target_id' => $item->target_id];
        }
      }
      if (!$gone) {
        return 'missing';
      }
      $trip->set('field_stops', $keep);
      $trip->save();
      $this->setOnBucketList($town, $account, TRUE);
      foreach ($gone as $stop) {
        if ($item = $this->stopItem($stop)) {
          $this->setOnBucketList($item, $account, TRUE);
        }
        if ((int) $stop->getOwnerId() === (int) $account->id()) {
          $stop->delete();
        }
      }
      return 'removed';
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
      if ($item = $this->stopItem($stop)) {
        $this->setOnBucketList($item, $account, TRUE);
      }
      if ((int) $stop->getOwnerId() === (int) $account->id()) {
        $stop->delete();
      }
      return 'removed';
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Saves a new order for the trip's stops.
   *
   * @param int[] $stop_ids
   *   The trip's stop ids in their new order; must be exactly the stops the
   *   trip has now.
   *
   * @return string
   *   'saved', 'mismatch' (not the trip's current stops), 'denied' or 'busy'.
   */
  public function reorderStops(NodeInterface $trip, array $stop_ids, AccountInterface $account): string {
    if (!$this->ownsTrip($trip, $account)) {
      return 'denied';
    }
    $stop_ids = array_map('intval', array_values($stop_ids));
    $lock_name = 'helper_module_trip_' . $trip->id();
    if (!$this->lock->acquire($lock_name)) {
      return 'busy';
    }
    try {
      $storage = $this->entityTypeManager->getStorage('node');
      $storage->resetCache([$trip->id()]);
      $trip = $storage->load($trip->id());
      $current = array_map('intval', array_column($trip->get('field_stops')->getValue(), 'target_id'));
      $sorted_new = $stop_ids;
      $sorted_current = $current;
      sort($sorted_new);
      sort($sorted_current);
      if ($sorted_new !== $sorted_current) {
        return 'mismatch';
      }
      if ($stop_ids !== $current) {
        $trip->set('field_stops', array_map(fn($id) => ['target_id' => $id], $stop_ids));
        $trip->save();
      }
      return 'saved';
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

}
