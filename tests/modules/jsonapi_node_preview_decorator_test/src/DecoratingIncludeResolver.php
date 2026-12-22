<?php

declare(strict_types=1);

namespace Drupal\jsonapi_node_preview_decorator_test;

use Drupal\jsonapi\IncludeResolver;
use Drupal\jsonapi\JsonApiResource\Data;

/**
 * Decorates the include resolver the way jsonapi_resources does.
 *
 * It extends the core class, skips the parent constructor, and passes the
 * include tree to the inner service. It cannot pass any extra parameter.
 *
 * @see \Drupal\jsonapi_resources\IncludeResolver
 *
 * @phpstan-ignore classExtendsInternalClass.classExtendsInternalClass (A decorator has to extend this class)
 */
class DecoratingIncludeResolver extends IncludeResolver {

  /**
   * Constructs a new DecoratingIncludeResolver.
   *
   * @param \Drupal\jsonapi\IncludeResolver $inner
   *   The include resolver service this one decorates.
   */
  public function __construct(protected IncludeResolver $inner) {
  }

  /**
   * {@inheritdoc}
   */
  protected function resolveIncludeTree(array $include_tree, Data $data, ?Data $includes = NULL) {
    return $this->inner->resolveIncludeTree($include_tree, $data, $includes);
  }

}
