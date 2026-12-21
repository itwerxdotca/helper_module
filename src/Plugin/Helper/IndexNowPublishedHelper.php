<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\Helper;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\helper_module\Attribute\Helper;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Keeps content visitors can't see out of IndexNow.
 *
 * The index_now module checks that visitors can see an item only when it is
 * created ('insert'); on every later save ('update') it sends the URL,
 * whoever may see it (AbstractEntityOperations::isEntityIndexable()). This
 * skips the ping when visitors could not see the item before the save and
 * still cannot after it: unpublished, or an audience other than Public
 * (AudienceHelper::isPublic()). A change from visible to hidden is still
 * sent, so search engines drop the page.
 *
 * Pings without an item in their context (the old URL after an alias
 * change) are left alone.
 *
 * Used by Drupal\helper_module\IndexNow\PublishedOnlyIndexNow.
 */
#[Helper(
  id: 'index_now_published',
  label: new TranslatableMarkup('IndexNow published only'),
  description: new TranslatableMarkup('Skips IndexNow pings for content visitors cannot see.'),
  weight: 40,
)]
class IndexNowPublishedHelper extends HelperBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs an IndexNowPublishedHelper object.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    private readonly PluginManagerInterface $helperManager,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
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
    );
  }

  /**
   * Whether a ping should be skipped.
   *
   * @param array $context
   *   The context IndexNow passes to sendRequest(); may hold 'entity'.
   */
  public function shouldSkip(array $context): bool {
    $entity = $context['entity'] ?? NULL;
    if (!$entity instanceof EntityPublishedInterface || $this->visible($entity)) {
      return FALSE;
    }
    $original = method_exists($entity, 'getOriginal') ? $entity->getOriginal() : ($entity->original ?? NULL);
    if ($original instanceof EntityPublishedInterface && $this->visible($original)) {
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Whether visitors may see an item: published, and Public for nodes.
   */
  protected function visible(EntityPublishedInterface $entity): bool {
    if (!$entity instanceof NodeInterface) {
      return $entity->isPublished();
    }
    try {
      $audience_helper = $this->helperManager->createInstance('audience');
      if (!method_exists($audience_helper, 'isPublic')) {
        throw new \LogicException('AudienceHelper has no isPublic() method.');
      }
      return $audience_helper->isPublic($entity);
    }
    catch (\Throwable $e) {
      $this->loggerFactory->get('helper_module')->error('An error occurred while loading the AudienceHelper plugin: @message', [
        '@message' => $e->getMessage(),
      ]);
      // Fail closed: no ping.
      return FALSE;
    }
  }

}
