<?php

namespace Drupal\jsonapi_node_preview\EventSubscriber;

use Drupal\jsonapi\EventSubscriber\ResourceObjectNormalizationCacher as BaseResourceObjectNormalizationCacher;
use Drupal\jsonapi\JsonApiResource\ResourceObject;

/**
 * Caches entity normalizations after the response has been sent.
 *
 * Extends the base service from JSON:API so that node previews never read
 * the cached normalization of the saved node.
 *
 * @see \Drupal\jsonapi\EventSubscriber\ResourceObjectNormalizationCacher
 */
class ResourceObjectNormalizationCacher extends BaseResourceObjectNormalizationCacher {

  /**
   * {@inheritdoc}
   *
   * A node preview has the same cache keys as the saved node. Drupal 10 reads
   * the cache for an object with a max-age of 0, so a preview would get the
   * saved node's normalization. Drupal 11 skips the cache for those objects
   * itself.
   */
  public function get(ResourceObject $object) {
    if ($object->getCacheMaxAge() === 0) {
      return FALSE;
    }
    return parent::get($object);
  }

}
