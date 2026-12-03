<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\Helper;

use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\helper_module\Attribute\Helper;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Account tabs on other members' pages.
 *
 * The profile page (user/{uid}) shows no tabs; its buttons (Follow,
 * Contact, Edit profile) are in user.html.twig. On someone else's other
 * account pages (Address book, Orders, Trips, Followers, Follow requests
 * and the like), visitors and members see only the View and Contact tabs.
 * The owner and people who can administer users see them all.
 * Used by helper_module_menu_local_tasks_alter().
 */
#[Helper(
  id: 'user_tabs',
  label: new TranslatableMarkup('Account tabs'),
  description: new TranslatableMarkup('Hides account tabs on other members\' pages.'),
  weight: 30,
)]
class UserTabsHelper extends HelperBase implements ContainerFactoryPluginInterface {

  /**
   * Tabs left on someone else's account pages.
   */
  public const PUBLIC_TABS = ['entity.user.canonical', 'entity.user.contact_form'];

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
   * Removes account tabs the viewer should not see.
   */
  public function alterUserTabs(array &$data, string $route_name, RefinableCacheableDependencyInterface $cacheability): void {
	if ($route_name === 'entity.user.canonical') {
	  $cacheability->addCacheContexts(['route']);
	  $data['tabs'] = [];
	  return;
	}
	$account = $this->routeMatch->getParameter('user');
	// Views paths such as user/%/trips hold the plain uid, not a loaded user.
	if (is_numeric($account)) {
	  $account = $this->entityTypeManager->getStorage('user')->load($account);
	}
	if (!$account instanceof UserInterface) {
	  return;
	}
	$cacheability->addCacheContexts(['user', 'route']);
	if ((int) $this->currentUser->id() === (int) $account->id() || $this->currentUser->hasPermission('administer users')) {
	  return;
	}
	foreach ($data['tabs'] as $level => $tabs) {
	  foreach ($tabs as $key => $tab) {
		$route = isset($tab['#link']['url']) ? $tab['#link']['url']->getRouteName() : NULL;
		if (!in_array($route, self::PUBLIC_TABS, TRUE)) {
		  unset($data['tabs'][$level][$key]);
		}
	  }
	}
  }

}