<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\Helper;

use Drupal\Component\Utility\SortArray;
use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\helper_module\Attribute\Helper;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Account tabs.
 *
 * The owner and people who can administer users get five tabs: Profile, My
 * trips, My bucket list, My check-ins and Settings ("View" shows as Profile,
 * "Edit" as Settings), also on the profile page itself. Under Settings a second
 * row: Account (the edit form itself, helper_module.links.task.yml), Address
 * book, Payment methods and Orders (Commerce's tabs, moved under Settings by
 * alterTaskDefinitions()). Any other tab they may use (Contact, Newsletters,
 * Shortcuts and the like) goes under a sixth tab, More, which links to the
 * first of them and shows them as a second row on their pages.
 *
 * Everyone else: no tabs on the profile page (its buttons, Follow, Contact
 * and Edit profile, are in user.html.twig); on a member's other account
 * pages only the View and Contact tabs.
 *
 * Used by helper_module_menu_local_tasks_alter() and
 * helper_module_local_tasks_alter().
 */
#[Helper(
  id: 'user_tabs',
  label: new TranslatableMarkup('Account tabs'),
  description: new TranslatableMarkup('Arranges the account tabs: five main tabs, Settings and More rows, View and Contact only on other members\' pages.'),
  weight: 30,
)]
class UserTabsHelper extends HelperBase implements ContainerFactoryPluginInterface {

  /**
   * Tabs left on someone else's account pages.
   */
  public const PUBLIC_TABS = ['entity.user.canonical', 'entity.user.contact_form'];

  /**
   * Main row for the owner and admins: route name => weight.
   */
  public const MAIN_TABS = [
    'entity.user.canonical' => 0,
    'view.tc_trips_itineraries.page_1' => 1,
    'view.tc_trips.page_1' => 2,
    'view.tc_check_ins.page_1' => 3,
    'entity.user.edit_form' => 4,
  ];

  /**
   * Commerce's tabs shown under Settings: plugin ID => weight.
   *
   * The Account tab (helper_module.links.task.yml) comes first, weight -10.
   */
  public const SETTINGS_TABS = [
    'commerce_order.address_book.overview' => 1,
    'entity.commerce_payment_method.collection' => 2,
    'views_view:view.commerce_user_orders.order_page' => 3,
  ];

  /**
   * Key of the More tab in the main row.
   */
  public const MORE_TAB = 'helper_module.user_more';

  /**
   * Weight of the More tab: after Settings.
   */
  public const MORE_WEIGHT = 5;

  /**
   * Constructs a UserTabsHelper object.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly RouteMatchInterface $routeMatch,
    private readonly AccountInterface $currentUser,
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
      $container->get('current_route_match'),
      $container->get('current_user'),
    );
  }

  /**
   * Moves Commerce's account tabs under Settings (tab definitions).
   *
   * Core gives a tab with a parent_id its parent's base route and marks the
   * parent active on the child's page (LocalTaskManager).
   */
  public function alterTaskDefinitions(array &$local_tasks): void {
    if (!isset($local_tasks['entity.user.edit_form'])) {
      return;
    }
    foreach (self::SETTINGS_TABS as $id => $weight) {
      if (isset($local_tasks[$id])) {
        $local_tasks[$id]['parent_id'] = 'entity.user.edit_form';
        $local_tasks[$id]['weight'] = $weight;
      }
    }
  }

  /**
   * Arranges the account tabs for the person viewing them.
   */
  public function alterUserTabs(array &$data, string $route_name, RefinableCacheableDependencyInterface $cacheability): void {
    $account = $this->routeMatch->getParameter('user');
    // Views paths such as user/%/trips hold the plain uid, not a loaded user.
    if (is_numeric($account)) {
      $account = $this->entityTypeManager->getStorage('user')->load($account);
    }
    if (!$account instanceof UserInterface) {
      if ($route_name === 'entity.user.canonical') {
        $data['tabs'] = [];
      }
      return;
    }
    $cacheability->addCacheContexts(['user', 'route']);

    if ((int) $this->currentUser->id() === (int) $account->id() || $this->currentUser->hasPermission('administer users')) {
      $this->arrangeOwnerTabs($data);
      return;
    }

    if ($route_name === 'entity.user.canonical') {
      $data['tabs'] = [];
      return;
    }
    foreach ($data['tabs'] as $level => $tabs) {
      foreach ($tabs as $key => $tab) {
        if (!in_array($this->tabRoute($tab), self::PUBLIC_TABS, TRUE)) {
          unset($data['tabs'][$level][$key]);
        }
      }
    }
  }

  /**
   * Main row of five tabs plus More, for the owner and admins.
   */
  protected function arrangeOwnerTabs(array &$data): void {
    $labels = [
      'entity.user.canonical' => $this->t('Profile'),
      'entity.user.edit_form' => $this->t('Settings'),
    ];
    $more = [];
    foreach ($data['tabs'][0] ?? [] as $key => $tab) {
      $route = $this->tabRoute($tab);
      if (isset(self::MAIN_TABS[$route])) {
        $data['tabs'][0][$key]['#weight'] = self::MAIN_TABS[$route];
        if (isset($labels[$route])) {
          $data['tabs'][0][$key]['#link']['title'] = $labels[$route];
        }
        continue;
      }
      unset($data['tabs'][0][$key]);
      if (Element::isVisibleElement($tab)) {
        $more[$key] = $tab;
      }
    }
    if (!$more) {
      return;
    }

    uasort($more, [SortArray::class, 'sortByWeightProperty']);
    $first = reset($more);
    $here = FALSE;
    foreach ($more as $tab) {
      $here = $here || !empty($tab['#active']);
    }
    $data['tabs'][0][self::MORE_TAB] = [
      '#theme' => 'menu_local_task',
      '#link' => [
        'title' => $this->t('More'),
        'url' => $first['#link']['url'],
        'localized_options' => [],
      ],
      '#active' => $here,
      '#weight' => self::MORE_WEIGHT,
      '#access' => $first['#access'] ?? NULL,
    ];
    if ($here) {
      $data['tabs'][1] = $more;
    }
  }

  /**
   * Route name of a tab's link, or NULL.
   */
  protected function tabRoute(array $tab): ?string {
    return isset($tab['#link']['url']) ? $tab['#link']['url']->getRouteName() : NULL;
  }

}
