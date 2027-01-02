<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\Helper;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\helper_module\Attribute\Helper;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Checks a member in to a listing or point of interest.
 *
 * Used by CheckInController (POST /check-in/{node}). Members have no
 * permission to create or delete a check-in (content type check_in); only
 * this helper makes one, with the member as author. It starts at Followers
 * on a private account and Public on a public one, as a trip does
 * (startingAudience()). Afterwards the member can change who it is shared
 * with, and nothing else (ProfilePrivacyHelper::sharingOnly()).
 *
 * Verified means: within MAX_DISTANCE of the place, accuracy of
 * MAX_ACCURACY or better, and no travel over MAX_SPEED in a straight line
 * from the member's last verified check-in. Too far away or travelling too
 * fast saves nothing (REFUSED_REASONS); a location that isn't precise
 * enough, or a place with no location, is saved as not verified, since the
 * member may well be there. The answer always gives the reasons. One
 * check-in a day per place, by the member's own time zone: a retry updates
 * one that was not verified, and a verified one is final for that day. A
 * lock per member stops a double tap.
 *
 * Location, accuracy, date and time are for the owner and admins only
 * (ProfilePrivacyHelper) and are never logged: a database error's message
 * can hold the saved values, so only the kind of error is logged.
 */
#[Helper(
  id: 'check_in',
  label: new TranslatableMarkup('Check-in'),
  description: new TranslatableMarkup('Checks a member in to a place and verifies it on the server.'),
  weight: 60,
)]
class CheckInHelper extends HelperBase implements ContainerFactoryPluginInterface {

  /**
   * Content types a member can check in to => their location field.
   */
  public const PLACE_LOCATION_FIELDS = [
    'listing' => 'field_street_location',
    'point_of_interest' => 'field_poi_location',
  ];

  /**
   * Furthest a verified check-in can be from the place, in metres.
   */
  public const MAX_DISTANCE = 150;

  /**
   * Roughest accuracy a verified check-in can have, in metres.
   */
  public const MAX_ACCURACY = 100;

  /**
   * Fastest possible travel between verified check-ins, in km/h.
   */
  public const MAX_SPEED = 1000;

  /**
   * Reasons that save nothing (decided December 31, 2026).
   */
  public const REFUSED_REASONS = ['too_far', 'travel'];

  /**
   * Constructs a CheckInHelper object.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LockBackendInterface $lock,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
    private readonly PluginManagerInterface $helperManager,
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
      $container->get('datetime.time'),
      $container->get('config.factory'),
      $container->get('logger.factory'),
      $container->get('plugin.manager.helper'),
    );
  }

  /**
   * Checks a member in to a place.
   *
   * @param \Drupal\node\NodeInterface $place
   *   The listing or point of interest.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The member.
   * @param mixed $latitude
   *   The device's latitude, as sent.
   * @param mixed $longitude
   *   The device's longitude, as sent.
   * @param mixed $accuracy
   *   The location's accuracy in metres, as sent.
   * @param bool $public
   *   The member's Make public choice.
   *
   * @return array
   *   - status: 'verified' or 'not_verified' (both saved); 'already'
   *     (verified there today), 'busy', 'invalid', 'denied' (not a place to
   *     check in to, too far or impossible travel) or 'error' (nothing
   *     saved).
   *   - reasons: why it is not verified or was denied: 'no_location',
   *     'too_far', 'accuracy', 'travel'.
   *   - message: what to tell the member, as plain text.
   */
  public function checkIn(NodeInterface $place, AccountInterface $account, mixed $latitude, mixed $longitude, mixed $accuracy, bool $public = FALSE): array {
    if (!$account->isAuthenticated() || !isset(self::PLACE_LOCATION_FIELDS[$place->bundle()]) || !$place->isPublished()) {
      return $this->result('denied', $this->t("You can't check in here."));
    }
    if (!$this->inRange($latitude, -90, 90) || !$this->inRange($longitude, -180, 180) || !$this->inRange($accuracy, 0, PHP_INT_MAX)) {
      return $this->result('invalid', $this->t("Your location couldn't be read, so nothing was saved. Please try again."));
    }

    $lock_name = 'helper_module_check_in_' . $account->id();
    $locked = FALSE;
    try {
      $locked = $this->lock->acquire($lock_name);
      if (!$locked) {
        return $this->result('busy', $this->t('Your check-in is already saving.'));
      }
      return $this->save($place, $account, (float) $latitude, (float) $longitude, (float) $accuracy, $public);
    }
    catch (\Throwable $e) {
      // The kind of error only: its message can hold the member's location.
      $this->loggerFactory->get('helper_module')->error('A check-in could not be saved (@type).', ['@type' => get_class($e)]);
      return $this->result('error', $this->t("Your check-in couldn't be saved. Please try again."));
    }
    finally {
      if ($locked) {
        $this->lock->release($lock_name);
      }
    }
  }

  /**
   * Applies the rules and saves the check-in; runs inside the lock.
   */
  protected function save(NodeInterface $place, AccountInterface $account, float $latitude, float $longitude, float $accuracy, bool $public): array {
    $storage = $this->entityTypeManager->getStorage('node');
    // The time now, not when the request began: it may have waited.
    $now = $this->time->getCurrentTime();

    $check_in = NULL;
    foreach ($storage->loadMultiple($this->todayIds($place, $account, $now)) as $earlier) {
      if ($earlier->get('field_check_in_verified')->value) {
        return $this->result('already', $this->t("You've already checked in to @place today.", ['@place' => $place->label()]));
      }
      $check_in ??= $earlier;
    }

    $reasons = $this->reasons($place, $account, $latitude, $longitude, $accuracy, $now);
    if (array_intersect(self::REFUSED_REASONS, array_keys($reasons))) {
      return $this->result('denied', $this->t("You're not checked in. @why", ['@why' => implode(' ', $reasons)]), array_keys($reasons));
    }
    $check_in ??= $storage->create([
      'type' => 'check_in',
      'uid' => $account->id(),
      'status' => NodeInterface::PUBLISHED,
      'field_place' => $place->id(),
      // Only on a new one: a retry keeps what the member chose since.
      'field_audience' => $this->startingAudience($account),
    ]);
    $check_in->setTitle($place->label());
    $check_in->setCreatedTime($now);
    $check_in->set('field_check_in_public', (int) $public);
    $check_in->set('field_check_in_location', ['lat' => $latitude, 'lng' => $longitude]);
    // Whole metres, rounded up; capped at what the field can hold.
    $check_in->set('field_check_in_accuracy', (int) ceil(min($accuracy, 2147483647)));
    $check_in->set('field_check_in_verified', $reasons ? 0 : 1);
    $check_in->save();

    if (!$reasons) {
      return $this->result('verified', $this->t("You're checked in to @place.", ['@place' => $place->label()]));
    }
    return $this->result('not_verified', $this->t('Your check-in is saved, but not verified. @why', ['@why' => implode(' ', $reasons)]), array_keys($reasons));
  }

  /**
   * Who a new check-in is shared with: as a new trip, by the account.
   *
   * @return string
   *   'followers' on a private account, 'public' on a public one; 'only_me'
   *   when the account can't be read, so nothing is shared by mistake.
   */
  protected function startingAudience(AccountInterface $account): string {
    try {
      $member = $this->entityTypeManager->getStorage('user')->load($account->id());
      $privacy_helper = $this->helperManager->createInstance('profile_privacy');
      if ($member instanceof UserInterface && method_exists($privacy_helper, 'isPrivate')) {
        return $privacy_helper->isPrivate($member) ? 'followers' : 'public';
      }
    }
    catch (\Exception $e) {
      $this->loggerFactory->get('helper_module')->error('A new check-in starts at Only me: the account could not be read (@type).', ['@type' => get_class($e)]);
    }
    return 'only_me';
  }

  /**
   * Why a check-in is not verified.
   *
   * @return array<string, string>
   *   Reason => what to tell the member; empty when it is verified.
   */
  protected function reasons(NodeInterface $place, AccountInterface $account, float $latitude, float $longitude, float $accuracy, int $now): array {
    $reasons = [];
    $location = $place->get(self::PLACE_LOCATION_FIELDS[$place->bundle()])->first();
    if (!$location || !is_numeric($location->lat) || !is_numeric($location->lng)) {
      $reasons['no_location'] = (string) $this->t('This place has no location on the map yet.');
    }
    elseif ($this->distance($latitude, $longitude, (float) $location->lat, (float) $location->lng) > self::MAX_DISTANCE) {
      $reasons['too_far'] = (string) $this->t("You're more than @metres m from this place.", ['@metres' => self::MAX_DISTANCE]);
    }
    if ($accuracy > self::MAX_ACCURACY) {
      $reasons['accuracy'] = (string) $this->t("Your phone's location isn't precise enough: it must be within @metres m.", ['@metres' => self::MAX_ACCURACY]);
    }

    $last = $this->lastVerified($account);
    $from = $last?->get('field_check_in_location')->first();
    if ($from) {
      $km = $this->distance($latitude, $longitude, (float) $from->lat, (float) $from->lng) / 1000;
      $hours = max(0, $now - $last->getCreatedTime()) / 3600;
      if ($km > self::MAX_SPEED * $hours) {
        $reasons['travel'] = (string) $this->t("It's too far from your last verified check-in for the time since then.");
      }
    }
    return $reasons;
  }

  /**
   * The member's check-ins at a place today, by their own time zone.
   *
   * @return int[]
   *   Node IDs, newest first.
   */
  protected function todayIds(NodeInterface $place, AccountInterface $account, int $now): array {
    $time_zone = $account->getTimeZone() ?: $this->configFactory->get('system.date')->get('timezone.default') ?: 'UTC';
    $midnight = (new \DateTimeImmutable('@' . $now))
      ->setTimezone(new \DateTimeZone($time_zone))
      ->setTime(0, 0);
    return $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'check_in')
      ->condition('uid', $account->id())
      ->condition('field_place', $place->id())
      ->condition('created', $midnight->getTimestamp(), '>=')
      ->sort('created', 'DESC')
      ->execute();
  }

  /**
   * The member's last verified check-in, at any place.
   */
  protected function lastVerified(AccountInterface $account): ?NodeInterface {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'check_in')
      ->condition('uid', $account->id())
      ->condition('field_check_in_verified', 1)
      ->sort('created', 'DESC')
      ->range(0, 1)
      ->execute();
    return $ids ? $storage->load(reset($ids)) : NULL;
  }

  /**
   * Distance in a straight line over the ground, in metres (haversine).
   */
  protected function distance(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2
      + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;
    return 2 * 6371000 * asin(sqrt(min(1.0, $a)));
  }

  /**
   * Whether a sent value is a number (not text) within a range.
   */
  protected function inRange(mixed $value, int $min, int $max): bool {
    return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= $min && $value <= $max;
  }

  /**
   * One answer. The message is plain text, for JSON: t() escapes for HTML.
   */
  protected function result(string $status, \Stringable $message, array $reasons = []): array {
    return [
      'status' => $status,
      'reasons' => $reasons,
      'message' => Html::decodeEntities((string) $message),
    ];
  }

}
