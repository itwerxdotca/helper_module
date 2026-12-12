<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\Helper;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\helper_module\Attribute\Helper;
use Drupal\path_alias\AliasManagerInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Real names in the URLs of every page under a member's account.
 *
 * The profile itself (/user/{uid}) gets its alias from Pathauto
 * (pattern /user/[user:field_user_fullname]). Core aliases only whole
 * paths, so pages under the account (/user/{uid}/trips, followers, and
 * any added later) would still show the number. When the member's real
 * name is set and the profile has its alias, those pages use it too:
 * /user/39/trips is shown as /user/ron-mac-quarrie/trips, and that URL
 * is read back as /user/39/trips. No real name: the number stays.
 * Used by Drupal\helper_module\PathProcessor\UserRealNamePathProcessor,
 * and by helper_module_index_now_url_alter() for the URLs sent to IndexNow.
 */
#[Helper(
  id: 'user_path',
  label: new TranslatableMarkup('Member real-name URLs'),
  description: new TranslatableMarkup('Uses the member\'s real-name alias for every page under their account.'),
  weight: 30,
)]
class UserPathHelper extends HelperBase implements ContainerFactoryPluginInterface {

  /**
   * The real name field RealName and the Pathauto pattern use.
   */
  public const NAME_FIELD = 'field_user_fullname';

  /**
   * Constructs a UserPathHelper object.
   */
  public function __construct(
  array $configuration,
  string $plugin_id,
  mixed $plugin_definition,
  private readonly EntityTypeManagerInterface $entityTypeManager,
  private readonly AliasManagerInterface $aliasManager,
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
    $container->get('path_alias.manager'),
  );
  }

  /**
   * Returns the member for /user/{uid}/..., when their real name is set.
   */
  public function memberWithRealName(string $path): ?UserInterface {
  if (!preg_match('#^/user/(\d+)/.#', $path, $m)) {
    return NULL;
  }
  $account = $this->entityTypeManager->getStorage('user')->load($m[1]);
  if (!$account instanceof UserInterface || !$account->hasField(self::NAME_FIELD) || $account->get(self::NAME_FIELD)->isEmpty()) {
    return NULL;
  }
  return $account;
  }

  /**
   * Outgoing: /user/39/trips becomes /user/ron-mac-quarrie/trips.
   */
  public function toAlias(string $path, ?string $langcode = NULL): string {
  $account = $this->memberWithRealName($path);
  if (!$account) {
    return $path;
  }
  $base = '/user/' . $account->id();
  $alias = $this->aliasManager->getAliasByPath($base, $langcode);
  if ($alias === $base) {
    return $path;
  }
  return $alias . substr($path, strlen($base));
  }

  /**
   * Incoming: /user/ron-mac-quarrie/trips becomes /user/39/trips.
   */
  public function fromAlias(string $path, ?string $langcode = NULL): string {
  if (!preg_match('#^(/user/[^/]+)(/.+)$#', $path, $m) || preg_match('#^/user/\d+$#', $m[1])) {
    return $path;
  }
  $source = $this->aliasManager->getPathByAlias($m[1], $langcode);
  if ($source === $m[1] || !preg_match('#^/user/\d+$#', $source)) {
    return $path;
  }
  $real = $source . $m[2];
  // Only when that member still has a real name.
  return $this->memberWithRealName($real) ? $real : $path;
  }

  /**
   * The public form of an absolute URL sent to IndexNow.
   *
   * IndexNow builds the old URL of a renamed page from the stored alias
   * text (Url::fromUri('base:...') in PathAliasOperations::buildAliasUrl()),
   * which skips path processors: /user/39/trips/... instead of
   * /user/ron-mac-quarrie/trips/.... This applies toAlias() to the path,
   * and drops a stray leading slash before the scheme and a trailing slash.
   */
  public function publicUrl(string $url): string {
  $url = preg_replace('#^/+(?=https?://)#', '', $url);
  $parts = parse_url($url);
  if (empty($parts['scheme']) || empty($parts['host'])) {
    return $url;
  }
  $path = $parts['path'] ?? '/';
  if ($path !== '/') {
    $path = rtrim($path, '/');
  }
  $path = $this->toAlias($path);
  return $parts['scheme'] . '://' . $parts['host']
    . (isset($parts['port']) ? ':' . $parts['port'] : '')
    . $path
    . (isset($parts['query']) ? '?' . $parts['query'] : '');
  }

}
