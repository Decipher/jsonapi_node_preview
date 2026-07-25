<?php

declare(strict_types=1);

namespace Drupal\jsonapi_node_preview\EventSubscriber;

use Drupal\jsonapi\EventSubscriber\ResourceObjectNormalizationCacher as BaseResourceObjectNormalizationCacher;
use Drupal\jsonapi\JsonApiResource\ResourceObject;

/**
 * Caches entity normalizations after the response has been sent.
 *
 * Extends the base service from JSON:API to be able to generate a lookup render
 * array that supports max-age.
 *
 * @see \Drupal\jsonapi\EventSubscriber\ResourceObjectNormalizationCacher
 */
class ResourceObjectNormalizationCacher extends BaseResourceObjectNormalizationCacher {

  /**
   * {@inheritdoc}
   *
   * Adds max-age to the render array so normalizations that should not be
   * cached, like node previews, are not stored into cache.
   */
  protected static function generateLookupRenderArray(ResourceObject $object) {
    $lookup_render_array = parent::generateLookupRenderArray($object);
    if (isset($lookup_render_array['#cache']) && is_array($lookup_render_array['#cache'])) {
      $lookup_render_array['#cache']['max-age'] = $object->getCacheMaxAge();
    }
    return $lookup_render_array;
  }

}
