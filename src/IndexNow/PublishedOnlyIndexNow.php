<?php

declare(strict_types=1);

namespace Drupal\helper_module\IndexNow;

use Drupal\index_now\Service\IndexNowInterface;

/**
 * Wraps the index_now module's IndexNow service (index_now.indexnow).
 *
 * Thin: the rule is in IndexNowPublishedHelper. Everything else goes
 * straight to the module's own service.
 *
 * When index_now is updated: check that IndexNowInterface still has only
 * sendRequest() and doSendRequest(). A new method there must be added here
 * too, or every save fails.
 */
class PublishedOnlyIndexNow implements IndexNowInterface {

  /**
   * Constructs the wrapper.
   *
   * @param \Drupal\index_now\Service\IndexNowInterface $inner
   *   The module's IndexNow service.
   */
  public function __construct(
    protected IndexNowInterface $inner,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function sendRequest(string $page_url, array $context = []): void {
    try {
      $helper = \Drupal::service('plugin.manager.helper')->createInstance('index_now_published');
      if (!method_exists($helper, 'shouldSkip')) {
        throw new \LogicException('The IndexNowPublishedHelper plugin is missing the required method shouldSkip.');
      }
      if ($helper->shouldSkip($context)) {
        return;
      }
    }
    catch (\Exception $e) {
      \Drupal::logger('helper_module')->error('An error occurred while loading the IndexNowPublishedHelper plugin: @message', [
        '@message' => $e->getMessage(),
      ]);
    }
    $this->inner->sendRequest($page_url, $context);
  }

  /**
   * {@inheritdoc}
   */
  public function doSendRequest(string $page_url, string $api_key): void {
    $this->inner->doSendRequest($page_url, $api_key);
  }

}
