<?php

declare(strict_types=1);

namespace Drupal\helper_module\Plugin\Helper;

use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\helper_module\Attribute\Helper;

/**
 * Keeps unpublished content out of IndexNow.
 *
 * The index_now module checks that visitors can see an item only when it is
 * created ('insert'); on every later save ('update') it sends the URL,
 * published or not (AbstractEntityOperations::isEntityIndexable()). This
 * skips the ping when the item was unpublished before the save and is still
 * unpublished after it. A change from published to unpublished is still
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
  description: new TranslatableMarkup('Skips IndexNow pings for content that stays unpublished.'),
  weight: 40,
)]
class IndexNowPublishedHelper extends HelperBase {

  /**
   * Whether a ping should be skipped.
   *
   * @param array $context
   *   The context IndexNow passes to sendRequest(); may hold 'entity'.
   */
  public function shouldSkip(array $context): bool {
    $entity = $context['entity'] ?? NULL;
    if (!$entity instanceof EntityPublishedInterface || $entity->isPublished()) {
      return FALSE;
    }
    $original = method_exists($entity, 'getOriginal') ? $entity->getOriginal() : ($entity->original ?? NULL);
    if ($original instanceof EntityPublishedInterface && $original->isPublished()) {
      return FALSE;
    }
    return TRUE;
  }

}
