<?php

declare(strict_types=1);

namespace Drupal\jsonapi_node_preview\Controller;

use Drupal\jsonapi\Controller\EntityResource as BaseEntityResource;
use Drupal\jsonapi\Exception\EntityAccessDeniedHttpException;
use Drupal\jsonapi\JsonApiResource\IncludedData;
use Drupal\jsonapi\JsonApiResource\ResourceObjectData;
use Drupal\jsonapi\ResourceResponse;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Process node preview requests.
 *
 * @see \Drupal\jsonapi\Controller\EntityResource
 *
 * @phpstan-ignore classExtendsInternalClass.classExtendsInternalClass (Core has no public API for this controller)
 */
class EntityResource extends BaseEntityResource {

  /**
   * Gets the preview of a node.
   *
   * @param \Drupal\node\NodeInterface $node_preview
   *   The node being previewed.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Drupal\jsonapi\ResourceResponse
   *   The response.
   *
   * @throws \Drupal\jsonapi\Exception\EntityAccessDeniedHttpException
   *   Thrown when access to the entity is not allowed.
   * @throws \Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException
   * @throws \Drupal\Component\Plugin\Exception\PluginNotFoundException
   */
  public function getIndividualNodePreview(NodeInterface $node_preview, Request $request): ResourceResponse {
    // Avoid caching previews at all.
    $node_preview->mergeCacheMaxAge(0);

    $resource_object = $this->entityAccessChecker->getAccessCheckedResourceObject($node_preview);
    if ($resource_object instanceof EntityAccessDeniedHttpException) {
      throw $resource_object;
    }
    $primary_data = new ResourceObjectData([$resource_object], 1);
    // The include resolver detects the preview from the route.
    $includes = $this->getIncludes($request, $primary_data);
    // getIncludes() returns the resolved includes, or NullIncludedData when
    // the request asks for none. Both are IncludedData.
    assert($includes instanceof IncludedData);
    return $this->buildWrappedResponse($primary_data, $request, $includes);
  }

}
