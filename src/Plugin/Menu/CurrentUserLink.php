<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\Menu;

use Drupal\Core\Menu\MenuLinkDefault;
use Drupal\Core\Menu\StaticMenuLinkOverridesInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Menu link to a page of the logged-in member's own account.
 *
 * For routes with a {user} parameter, such as user/{user}/trips: the link
 * gets the logged-in member's uid, so every member reaches their own page
 * (and its alias, once account pages have one). Links using this class are
 * listed in helper_module.links.menu.yml (class: this class).
 */
class CurrentUserLink extends MenuLinkDefault {

  /**
   * Constructs a CurrentUserLink object.
   */
  public function __construct(
	array $configuration,
	$plugin_id,
	$plugin_definition,
	StaticMenuLinkOverridesInterface $static_override,
	protected AccountInterface $currentUser,
  ) {
	parent::__construct($configuration, $plugin_id, $plugin_definition, $static_override);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
	return new static(
	  $configuration,
	  $plugin_id,
	  $plugin_definition,
	  $container->get('menu_link.static.overrides'),
	  $container->get('current_user'),
	);
  }

  /**
   * {@inheritdoc}
   */
  public function getRouteParameters() {
	return ['user' => (string) $this->currentUser->id()] + parent::getRouteParameters();
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts() {
	return array_merge(parent::getCacheContexts(), ['user']);
  }

}