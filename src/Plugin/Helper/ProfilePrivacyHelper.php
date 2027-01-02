<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\Helper;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\helper_module\Attribute\Helper;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Private profiles, contact between mutual followers, owner-only fields.
 *
 * - Profile: on a private account, only the member, admins and the member's
 *   approved followers see the whole profile; everyone else sees only the
 *   fields in OPEN_USER_FIELDS (name, picture, banner, Private account).
 *   An empty Private account counts as private, as on the profile page.
 * - Contact: only between mutual followers, or for admins (decided
 *   December 21), on every account.
 * - Owner-only fields: trip dates, stop dates, stop notes, and a check-in's
 *   location, accuracy, date and time are shown only to the item's owner
 *   and admins, wherever the item is read (pages, Views, JSON:API, REST).
 *   Only admins may filter or sort on them through JSON:API, so a hidden
 *   value can't be worked out (filterAccess()).
 * - Sharing-only content: a check-in's owner may change its Audience and
 *   Shared with, and nothing else (sharingOnly()).
 * - Going public: a member makes their own account public only with their
 *   password (ConfirmIdentityHelper, 10 minutes). On the Account form,
 *   switching Private account off opens a "Make your account public?"
 *   pop-up with a Password box (alterAccountForm(), js/header-height.js in
 *   the theme, ConfirmIdentityController), and a validation rule on the
 *   field refuses it on every other save path (needsConfirmToGoPublic(),
 *   PrivateAccountConfirmedConstraint).
 *
 * The field rules are field access, so every place that renders or serves
 * a field follows them. Used by helper_module_entity_field_access(),
 * helper_module_jsonapi_entity_field_filter_access(),
 * helper_module_preprocess_user(), helper_module_form_user_form_alter(),
 * helper_module_entity_bundle_field_info_alter(), ContactRouteSubscriber
 * and PrivateAccountConfirmedConstraintValidator.
 */
#[Helper(
  id: 'profile_privacy',
  label: new TranslatableMarkup('Profile privacy'),
  description: new TranslatableMarkup('Private profiles, contact between mutual followers, owner-only fields.'),
  weight: 50,
)]
class ProfilePrivacyHelper extends HelperBase implements ContainerFactoryPluginInterface {

  /**
   * The member field that makes an account private.
   */
  public const PRIVATE_FIELD = 'field_private_account';

  /**
   * Member fields everyone may see, also on a private account.
   *
   * Every other configurable member field is hidden from people who may not
   * see the whole profile, so new fields stay hidden until added here.
   */
  public const OPEN_USER_FIELDS = [
    'field_user_fullname',
    'user_picture',
    'field_banner_colour',
    'field_banner_image',
    'field_private_account',
  ];

  /**
   * Content fields only the item's owner and admins may see.
   */
  public const OWNER_ONLY_FIELDS = [
    'field_trip_start',
    'field_trip_end',
    'field_stop_date',
    'field_stop_notes',
    'field_check_in_location',
    'field_check_in_accuracy',
  ];

  /**
   * Fields every content type has that are owner-only on some types.
   *
   * Content type => field names. A check-in's created date is the time of
   * the visit; other content keeps its dates.
   */
  public const OWNER_ONLY_TYPE_FIELDS = [
    'check_in' => ['created', 'changed', 'revision_timestamp'],
  ];

  /**
   * Content types whose owner may change only who it is shared with.
   *
   * The server makes a check-in (CheckInHelper); afterwards its owner can
   * change its Audience and Shared with, and nothing else.
   */
  public const SHARING_ONLY_TYPES = ['check_in'];

  /**
   * The form key of the "Make your account public?" pop-up.
   */
  public const GO_PUBLIC = 'tc_go_public';

  /**
   * Constructs a ProfilePrivacyHelper object.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    private readonly PluginManagerInterface $helperManager,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
    private readonly AccountProxyInterface $currentUser,
    private readonly EntityTypeManagerInterface $entityTypeManager,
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
      $container->get('plugin.manager.helper'),
      $container->get('logger.factory'),
      $container->get('current_user'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * Whether an account is private (an empty setting counts as private).
   */
  public function isPrivate(UserInterface $member): bool {
    if (!$member->hasField(self::PRIVATE_FIELD)) {
      return FALSE;
    }
    $value = $member->get(self::PRIVATE_FIELD)->value;
    return $value === NULL || (bool) $value;
  }

  /**
   * Whether a viewer may see a member's whole profile.
   */
  public function canSeeProfile(UserInterface $member, AccountInterface $viewer): bool {
    if ($viewer->isAuthenticated() && (int) $viewer->id() === (int) $member->id()) {
      return TRUE;
    }
    if ($viewer->hasPermission('administer users') || !$this->isPrivate($member)) {
      return TRUE;
    }
    return $viewer->isAuthenticated() && in_array((int) $member->id(), $this->followingIds((int) $viewer->id()), TRUE);
  }

  /**
   * Whether a viewer may contact a member: mutual followers, or admins.
   */
  public function canContact(UserInterface $member, AccountInterface $viewer): bool {
    if ($viewer->hasPermission('administer users')) {
      return TRUE;
    }
    $viewer_id = (int) $viewer->id();
    $member_id = (int) $member->id();
    if (!$viewer->isAuthenticated() || $viewer_id === $member_id) {
      return FALSE;
    }
    return in_array($member_id, $this->followingIds($viewer_id), TRUE)
      && in_array($viewer_id, $this->followingIds($member_id), TRUE);
  }

  /**
   * Field access for member fields and owner-only fields.
   *
   * Viewing: results vary by viewer and are cleared when the member, the item
   * or a follow changes. Editing stays with the forms and permissions, except
   * on content whose owner may change only its sharing (sharingOnly()).
   */
  public function fieldAccess(string $operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    if ($operation === 'edit' && $items !== NULL) {
      return $this->sharingOnly($items, $account);
    }
    if ($operation !== 'view' || $items === NULL) {
      return AccessResult::neutral();
    }
    $entity = $items->getEntity();
    $name = $field_definition->getName();

    // Notification switches: the member's own and admins', always.
    if ($entity instanceof UserInterface && NotificationHelper::isSwitch($name)) {
      $own = $account->isAuthenticated() && (int) $entity->id() === (int) $account->id();
      return AccessResult::forbiddenIf(!$own && !$account->hasPermission('administer users'))
        ->cachePerUser();
    }

    if ($entity instanceof UserInterface) {
      if ($field_definition->getFieldStorageDefinition()->isBaseField() || in_array($name, self::OPEN_USER_FIELDS, TRUE)) {
        return AccessResult::neutral();
      }
      return AccessResult::forbiddenIf(!$this->canSeeProfile($entity, $account))
        ->cachePerUser()
        ->addCacheableDependency($entity)
        ->addCacheTags($this->followTags((int) $entity->id(), (int) $account->id()));
    }

    if ($entity instanceof NodeInterface && $this->isOwnerOnly($name, $entity->bundle())) {
      $owner = $account->isAuthenticated() && (int) $entity->getOwnerId() === (int) $account->id();
      return AccessResult::forbiddenIf(!$owner && !$account->hasPermission('bypass node access'))
        ->cachePerUser()
        ->addCacheableDependency($entity);
    }

    return AccessResult::neutral();
  }

  /**
   * Edit access on content whose owner may change only who it is shared with.
   *
   * Everything but Audience and Shared with is refused to all but admins, so
   * those fields are left off the edit form and refused by JSON:API.
   */
  protected function sharingOnly(FieldItemListInterface $items, AccountInterface $account): AccessResultInterface {
    $entity = $items->getEntity();
    if (!$entity instanceof NodeInterface
      || !in_array($entity->bundle(), self::SHARING_ONLY_TYPES, TRUE)
      || in_array($items->getName(), [AudienceHelper::AUDIENCE_FIELD, AudienceHelper::SHARED_FIELD], TRUE)) {
      return AccessResult::neutral();
    }
    return AccessResult::forbiddenIf(!$account->hasPermission('bypass node access'))
      ->cachePerPermissions();
  }

  /**
   * Whether JSON:API may filter or sort on a field: owner-only, admins only.
   *
   * JSON:API asks before it has any item, so the owner can't be told apart
   * here and fieldAccess() has no answer. Core passes the shared created,
   * changed and revision dates without a content type, unless the type has
   * its own setting for them (core.base_field_override.node.check_in.created
   * and so on, site config): that is what gets them refused on check-ins.
   */
  public function filterAccess(FieldDefinitionInterface $field_definition, AccountInterface $account): AccessResultInterface {
    if ($field_definition->getTargetEntityTypeId() !== 'node' || !$this->isOwnerOnly($field_definition->getName(), $field_definition->getTargetBundle())) {
      return AccessResult::neutral();
    }
    return AccessResult::forbiddenIf(!$account->hasPermission('bypass node access'))
      ->cachePerPermissions();
  }

  /**
   * Whether a content field is for the item's owner and admins only.
   */
  protected function isOwnerOnly(string $name, ?string $type): bool {
    return in_array($name, self::OWNER_ONLY_FIELDS, TRUE)
      || in_array($name, self::OWNER_ONLY_TYPE_FIELDS[$type ?? ''] ?? [], TRUE);
  }

  /**
   * The Account form's Private account switch.
   *
   * - An empty Private account shows switched on: it counts as private
   *   (isPrivate()), but core's checkbox shows an empty value as off
   *   (BooleanCheckboxWidget), so saving the form made the account public.
   * - On the member's own private account, unless they confirmed it's them
   *   in the last 10 minutes (ConfirmIdentityHelper), the form carries the
   *   "Make your account public?" pop-up (Bootstrap modal markup, as the
   *   trips "remove town" pop-up). The theme's js/header-height.js opens it
   *   when the switch goes off and switches it back on for Cancel. Make
   *   public sends the password to /user/confirm/check
   *   (ConfirmIdentityController); once it's right the form saves, and the
   *   field's validation rule lets the change through. The password is never
   *   part of the form. Admins editing someone else's account are not asked,
   *   as with core's Current password.
   */
  public function alterAccountForm(array &$form, FormStateInterface $form_state): void {
    // BooleanCheckboxWidget handles its own values (multiple_values: TRUE),
    // so the checkbox sits at widget/value, with no delta.
    if (!isset($form[self::PRIVATE_FIELD]['widget']['value'])) {
      return;
    }
    $form_object = $form_state->getFormObject();
    $member = $form_object instanceof EntityFormInterface ? $form_object->getEntity() : NULL;
    if (!$member instanceof UserInterface || $member->isNew() || !$this->isPrivate($member)) {
      return;
    }
    $form[self::PRIVATE_FIELD]['widget']['value']['#default_value'] = TRUE;
    if ((int) $member->id() !== (int) $this->currentUser->id()) {
      return;
    }

    // The pop-up depends on a 10-minute window, so this form isn't cached.
    $form['#cache']['max-age'] = 0;
    $confirm = $this->confirmHelper();
    if ($confirm && $confirm->isConfirmed()) {
      return;
    }
    $form[self::GO_PUBLIC] = $this->goPublicModal();
  }

  /**
   * The "Make your account public?" pop-up (Bootstrap modal).
   *
   * Container keys carry the tc_go_public_ prefix: in a form, a container
   * also becomes a group named after its key, and a plain key such as
   * "content" pulled the "Social links" group into the pop-up. The Password
   * box has no name, so it is never sent with the form; the script sends it
   * to the URL in data-tc-go-public-check (with its CSRF token) and shows
   * any message in the invalid-feedback under it.
   */
  protected function goPublicModal(): array {
    $button = fn(string $label, array $classes, string $data) => [
      '#type' => 'html_tag',
      '#tag' => 'button',
      '#value' => $label,
      '#attributes' => ['type' => 'button', 'class' => $classes, $data => ''],
    ];
    return [
      '#type' => 'container',
      '#weight' => 1000,
      '#attributes' => [
        'class' => ['modal', 'fade'],
        'id' => 'tc-go-public',
        'tabindex' => '-1',
        'aria-labelledby' => 'tc-go-public-title',
        'aria-hidden' => 'true',
        'data-tc-go-public' => '',
        'data-tc-go-public-check' => Url::fromRoute('helper_module.confirm_identity_check')->toString(),
      ],
      'tc_go_public_dialog' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['modal-dialog', 'modal-dialog-centered']],
        'tc_go_public_content' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['modal-content']],
          'tc_go_public_header' => [
            '#type' => 'container',
            '#attributes' => ['class' => ['modal-header']],
            'title' => [
              '#type' => 'html_tag',
              '#tag' => 'h2',
              '#value' => $this->t('Make your account public?'),
              '#attributes' => ['class' => ['modal-title', 'fs-5'], 'id' => 'tc-go-public-title'],
            ],
            'close' => [
              '#type' => 'html_tag',
              '#tag' => 'button',
              '#attributes' => [
                'type' => 'button',
                'class' => ['btn-close'],
                'aria-label' => $this->t('Close'),
                'data-tc-go-public-cancel' => '',
              ],
            ],
          ],
          'tc_go_public_body' => [
            '#type' => 'container',
            '#attributes' => ['class' => ['modal-body']],
            'profile' => [
              '#type' => 'html_tag',
              '#tag' => 'p',
              '#value' => $this->t('Anyone will be able to see your profile and everything you’ve posted, and people can follow you without asking. Your pending follow requests will be approved.'),
            ],
            'private' => [
              '#type' => 'html_tag',
              '#tag' => 'p',
              '#value' => $this->t('Your address, payment details, trip and stop dates and stop notes stay private. You can still change who sees each item in its own settings.'),
            ],
            'tc_go_public_password' => [
              '#type' => 'container',
              'label' => [
                '#type' => 'html_tag',
                '#tag' => 'label',
                '#value' => $this->t('Enter your password to confirm'),
                '#attributes' => ['for' => 'tc-go-public-pass', 'class' => ['form-label']],
              ],
              'input' => [
                '#type' => 'html_tag',
                '#tag' => 'input',
                '#attributes' => [
                  'type' => 'password',
                  'id' => 'tc-go-public-pass',
                  'class' => ['form-control'],
                  'autocomplete' => 'current-password',
                  'aria-describedby' => 'tc-go-public-feedback',
                  'data-tc-go-public-pass' => '',
                ],
              ],
              'feedback' => [
                '#type' => 'html_tag',
                '#tag' => 'div',
                '#attributes' => [
                  'id' => 'tc-go-public-feedback',
                  'class' => ['invalid-feedback'],
                  'aria-live' => 'polite',
                  'data-tc-go-public-feedback' => '',
                ],
              ],
            ],
          ],
          'tc_go_public_footer' => [
            '#type' => 'container',
            '#attributes' => ['class' => ['modal-footer']],
            'cancel' => $button((string) $this->t('Cancel'), ['btn', 'btn-light', 'border'], 'data-tc-go-public-cancel'),
            'ok' => $button((string) $this->t('Make public'), ['btn', 'btn-primary'], 'data-tc-go-public-ok'),
          ],
        ],
      ],
    ];
  }

  /**
   * Whether saving would make the member's own account public unconfirmed.
   *
   * TRUE when the current member is saving their own account, it was private
   * (an empty setting counts), it is now public, and they haven't confirmed
   * it's them in the last 10 minutes (or the check can't be loaded). Saves
   * of other accounts (admins) and to private are never stopped.
   */
  public function needsConfirmToGoPublic(UserInterface $member): bool {
    if ($member->isNew() || !$member->hasField(self::PRIVATE_FIELD) || $this->isPrivate($member)) {
      return FALSE;
    }
    if (!$this->currentUser->isAuthenticated() || (int) $member->id() !== (int) $this->currentUser->id()) {
      return FALSE;
    }
    $saved = $this->entityTypeManager->getStorage('user')->loadUnchanged($member->id());
    if (!$saved instanceof UserInterface || !$this->isPrivate($saved)) {
      return FALSE;
    }
    $confirm = $this->confirmHelper();
    return !$confirm || !$confirm->isConfirmed();
  }

  /**
   * Adds the "Confirm it's you" rule to the Private account field.
   *
   * @param \Drupal\Core\Field\FieldDefinitionInterface[] $fields
   *   The user bundle's fields, from hook_entity_bundle_field_info_alter().
   */
  public function addFieldConstraints(array &$fields, string $entity_type_id): void {
    if ($entity_type_id === 'user' && isset($fields[self::PRIVATE_FIELD]) && method_exists($fields[self::PRIVATE_FIELD], 'addConstraint')) {
      $fields[self::PRIVATE_FIELD]->addConstraint('HelperModulePrivateAccountConfirmed');
    }
  }

  /**
   * Cache tags Flag clears when a follow to either account changes.
   *
   * @return string[]
   *   Tags for both accounts (Flagging::getCacheTagsToInvalidate()).
   */
  public function followTags(int ...$uids): array {
    $tags = [];
    foreach ($uids as $uid) {
      if ($uid > 0) {
        $tags[] = 'flagging:' . FollowAccessHelper::FOLLOWING_FLAG . ':user:' . $uid;
      }
    }
    return $tags;
  }

  /**
   * ConfirmIdentityHelper, or NULL (logged) when it can't be loaded.
   */
  protected function confirmHelper(): ?ConfirmIdentityHelper {
    try {
      $confirm = $this->helperManager->createInstance('confirm_identity');
      if (!$confirm instanceof ConfirmIdentityHelper) {
        throw new \LogicException('The confirm_identity plugin is not a ConfirmIdentityHelper.');
      }
      return $confirm;
    }
    catch (\Throwable $e) {
      $this->loggerFactory->get('helper_module')->error('An error occurred while loading the ConfirmIdentityHelper plugin: @message', [
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Accounts a member follows, from FollowAccessHelper.
   *
   * @return int[]
   *   Followed account IDs; empty when the helper fails.
   */
  protected function followingIds(int $uid): array {
    try {
      $follow_helper = $this->helperManager->createInstance('follow_access');
      if (!method_exists($follow_helper, 'followingIds')) {
        throw new \LogicException('FollowAccessHelper has no followingIds() method.');
      }
      return $follow_helper->followingIds($uid);
    }
    catch (\Throwable $e) {
      $this->loggerFactory->get('helper_module')->error('An error occurred while loading the FollowAccessHelper plugin: @message', [
        '@message' => $e->getMessage(),
      ]);
      return [];
    }
  }

}
