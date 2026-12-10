<?php

declare(strict_types=1);

namespace Drupal\helper_module\PathProcessor;

use Drupal\Core\PathProcessor\InboundPathProcessorInterface;
use Drupal\Core\PathProcessor\OutboundPathProcessorInterface;
use Drupal\Core\Render\BubbleableMetadata;
use Symfony\Component\HttpFoundation\Request;

/**
 * Real-name URLs for pages under a member's account (see UserPathHelper).
 *
 * Incoming runs before core's alias processor (priority 110 > 100), so a
 * trip alias under /user/{uid}/trips/... still resolves. Outgoing runs
 * after it (priority 250 < 300).
 */
class UserRealNamePathProcessor implements InboundPathProcessorInterface, OutboundPathProcessorInterface {

  /**
   * {@inheritdoc}
   */
  public function processInbound($path, Request $request) {
    if (!str_starts_with($path, '/user/')) {
      return $path;
    }
    try {
      $helper = \Drupal::service('plugin.manager.helper')->createInstance('user_path');
      if (method_exists($helper, 'fromAlias')) {
        return $helper->fromAlias($path);
      }
      throw new \LogicException('The UserPathHelper plugin is missing the required method fromAlias.');
    }
    catch (\Exception $e) {
      \Drupal::logger('helper_module')->error('An error occurred while loading the UserPathHelper plugin: @message', ['@message' => $e->getMessage()]);
      return $path;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function processOutbound($path, &$options = [], ?Request $request = NULL, ?BubbleableMetadata $bubbleable_metadata = NULL) {
    if (!empty($options['alias']) || !preg_match('#^/user/(\d+)/.#', $path, $m)) {
      return $path;
    }
    try {
      $helper = \Drupal::service('plugin.manager.helper')->createInstance('user_path');
      if (!method_exists($helper, 'toAlias')) {
        throw new \LogicException('The UserPathHelper plugin is missing the required method toAlias.');
      }
      if ($bubbleable_metadata) {
        // The URL changes when the member's name or alias changes.
        $bubbleable_metadata->addCacheTags(['user:' . $m[1], 'path_alias_list']);
      }
      $langcode = isset($options['language']) ? $options['language']->getId() : NULL;
      return $helper->toAlias($path, $langcode);
    }
    catch (\Exception $e) {
      \Drupal::logger('helper_module')->error('An error occurred while loading the UserPathHelper plugin: @message', ['@message' => $e->getMessage()]);
      return $path;
    }
  }

}
