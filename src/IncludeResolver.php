<?php

namespace Drupal\jsonapi_node_preview;

use Drupal\jsonapi\IncludeResolver as BaseIncludeResolver;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\Plugin\Field\FieldType\EntityReferenceItem;
use Drupal\jsonapi\Access\EntityAccessChecker;
use Drupal\jsonapi\Exception\EntityAccessDeniedHttpException;
use Drupal\jsonapi\JsonApiResource\Data;
use Drupal\jsonapi\JsonApiResource\IncludedData;
use Drupal\jsonapi\JsonApiResource\LabelOnlyResourceObject;
use Drupal\jsonapi\JsonApiResource\ResourceIdentifierInterface;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\jsonapi\JsonApiResource\ResourceObjectData;
use Drupal\jsonapi_node_preview\Routing\Routes;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Resolves included resources for an entity or collection of entities.
 *
 * Overwrites several methods from Drupal\jsonapi\IncludeResolver, adding
 * support for $in_preview parameter.
 *
 * @see \Drupal\jsonapi\IncludeResolver
 */
class IncludeResolver extends BaseIncludeResolver {

  /**
   * The request stack, when available.
   *
   * Optional so that a container which still holds the old two argument
   * definition keeps working. Without it, preview detection relies on the
   * explicit parameter alone.
   *
   * @var \Symfony\Component\HttpFoundation\RequestStack|null
   */
  protected $requestStack;

  /**
   * Constructs a new IncludeResolver.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\jsonapi\Access\EntityAccessChecker $entity_access_checker
   *   The entity access checker.
   * @param \Symfony\Component\HttpFoundation\RequestStack|null $request_stack
   *   The request stack.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, EntityAccessChecker $entity_access_checker, ?RequestStack $request_stack = NULL) {
    parent::__construct($entity_type_manager, $entity_access_checker);
    $this->requestStack = $request_stack;
  }

  /**
   * Tells whether the current request is a node preview request.
   *
   * Decorators of this service (jsonapi_resources, for example) call into
   * this resolver without the preview parameter, so the parameter alone is
   * not a reliable signal. The route is. This module flags its preview
   * routes with a route default, which becomes a request attribute.
   *
   * @see \Drupal\jsonapi_node_preview\Routing\Routes::routes()
   */
  protected function isPreviewRequest(): bool {
    return (bool) $this->requestStack?->getCurrentRequest()?->attributes->get(Routes::PREVIEW_ROUTE_FLAG_KEY);
  }

  /**
   * {@inheritdoc}
   *
   * Overwrites Drupal\jsonapi\IncludeResolver::resolve() with support for
   * $in_preview parameter. Due to IncludeResolver::resolve() being marked
   * internal, keep in sync with that method whenever it changes.
   *
   * @param bool $in_preview
   *   A flag to tell whether data is in preview mode.
   *
   * @throws \Drupal\Core\TypedData\Exception\MissingDataException
   */
  public function resolve($data, $include_parameter, bool $in_preview = FALSE) {
    $in_preview = $in_preview || $this->isPreviewRequest();
    assert($data instanceof ResourceObject || $data instanceof ResourceObjectData);
    $data = $data instanceof ResourceObjectData ? $data : new ResourceObjectData([$data], 1);
    $include_tree = static::toIncludeTree($data, $include_parameter);
    return IncludedData::deduplicate($this->resolveIncludeTree($include_tree, $data, NULL, $in_preview));
  }

  /**
   * {@inheritdoc}
   *
   * Overwrites Drupal\jsonapi\IncludeResolver::resolveIncludeTree() with
   * support for $in_preview parameter. Due to
   * IncludeResolver::resolveIncludeTree() being marked internal, keep in sync
   * with that method whenever it changes.
   *
   * Search for "// CUSTOM MODIFICATION" to easily keep track of changed lines
   * in this method.
   *
   * @param bool $in_preview
   *   A flag to tell whether data is in preview mode.
   *
   * @throws \Drupal\Core\TypedData\Exception\MissingDataException
   */
  protected function resolveIncludeTree(array $include_tree, Data $data, ?Data $includes = NULL, bool $in_preview = FALSE) {
    // Decorators call this method directly and cannot pass the preview
    // parameter, so derive it from the request as well.
    $in_preview = $in_preview || $this->isPreviewRequest();
    $includes = is_null($includes) ? new IncludedData([]) : $includes;
    foreach ($include_tree as $field_name => $children) {
      $references = [];
      foreach ($data as $resource_object) {
        // Some objects in the collection may be LabelOnlyResourceObjects or
        // EntityAccessDeniedHttpException objects.
        assert($resource_object instanceof ResourceIdentifierInterface);
        $public_field_name = $resource_object->getResourceType()->getPublicName($field_name);

        if ($resource_object instanceof LabelOnlyResourceObject) {
          $message = "The current user is not allowed to view this relationship.";
          $exception = new EntityAccessDeniedHttpException($resource_object->getEntity(), AccessResult::forbidden("The user only has authorization for the 'view label' operation."), '', $message, $public_field_name);
          $includes = IncludedData::merge($includes, new IncludedData([$exception]));
          continue;
        }
        elseif (!$resource_object instanceof ResourceObject) {
          continue;
        }

        // Not all entities in $entity_collection will be of the same bundle and
        // may not have all of the same fields. Therefore, calling
        // $resource_object->get($a_missing_field_name) will result in an
        // exception.
        if (!$resource_object->hasField($public_field_name)) {
          continue;
        }
        $field_list = $resource_object->getField($public_field_name);
        // Config entities don't have real fields and can't have relationships.
        if (!$field_list instanceof FieldItemListInterface) {
          continue;
        }
        $field_access = $field_list->access('view', NULL, TRUE);
        if (!$field_access->isAllowed()) {
          $message = 'The current user is not allowed to view this relationship.';
          $exception = new EntityAccessDeniedHttpException($field_list->getEntity(), $field_access, '', $message, $public_field_name);
          $includes = IncludedData::merge($includes, new IncludedData([$exception]));
          continue;
        }
        $storage_definition = $field_list->getFieldDefinition()->getFieldStorageDefinition();
        $target_type = $storage_definition->getSetting('target_type');
        assert(!empty($target_type));
        // CUSTOM MODIFICATION STARTS.
        // A revisioned reference, such as one from entity_reference_revisions,
        // stores a target revision id. Check for that property, so this module
        // needs no class from another module.
        $is_revision = $storage_definition->getPropertyDefinition('target_revision_id') !== NULL;
        // CUSTOM MODIFICATION ENDS.
        foreach ($field_list as $field_item) {
          assert($field_item instanceof EntityReferenceItem);
          // CUSTOM MODIFICATION STARTS.
          // $references[$target_type][] = $field_item->get($field_item::mainPropertyName())->getValue();
          // Record one entry for each field item. Keep the entity the field
          // item holds, which in a preview has the changes that are not saved.
          // Keep the id to load when there is no such entity. For a revisioned
          // reference, keep the revision id, so a non-default revision resolves
          // to the right included data. Otherwise keep the plain target id.
          $references[$target_type][] = [
            'entity' => $in_preview ? $field_item->entity : NULL,
            'id' => $is_revision
              ? $field_item->get('target_revision_id')->getValue()
              : $field_item->get($field_item::mainPropertyName())->getValue(),
            'is_revision' => $is_revision,
          ];
          // CUSTOM MODIFICATION ENDS.
        }
      }
      // CUSTOM MODIFICATION STARTS.
      // foreach ($references as $target_type => $ids) {
      //   $entity_storage = $this->entityTypeManager->getStorage($target_type);
      //   $targeted_entities = $entity_storage->loadMultiple(array_unique($ids));
      foreach ($references as $target_type => $items) {
        // Build the targeted entities in field order. Use the entity the field
        // item holds when there is one. Collect the ids of the others so they
        // load in as few queries as possible. Keep plain ids and revision ids
        // apart, because they load with different methods.
        $targeted_entities = [];
        $plain_ids = [];
        $revision_ids = [];
        foreach ($items as $delta => $item) {
          if ($item['entity'] instanceof EntityInterface) {
            $targeted_entities[$delta] = $item['entity'];
            continue;
          }
          $targeted_entities[$delta] = NULL;
          // An entity that is not saved yet has no id. It must never go to a
          // query.
          if ($item['id'] === NULL || $item['id'] === '') {
            continue;
          }
          if ($item['is_revision']) {
            $revision_ids[$delta] = $item['id'];
          }
          else {
            $plain_ids[$delta] = $item['id'];
          }
        }

        if ($plain_ids || $revision_ids) {
          $entity_storage = $this->entityTypeManager->getStorage($target_type);
          // Load a plain reference by its target id.
          if ($plain_ids) {
            $loaded = $entity_storage->loadMultiple(array_unique($plain_ids));
            foreach ($plain_ids as $delta => $id) {
              if (isset($loaded[$id])) {
                $targeted_entities[$delta] = $loaded[$id];
              }
            }
          }
          // Load a revisioned reference by its revision id, so a non-default
          // revision resolves to the revision the parent points to, not the
          // default one. This is the fix for the wrong revision in includes.
          // The storage of a revisionable entity type implements the revision
          // interface. Guard for the rare storage that does not.
          if ($revision_ids && $entity_storage instanceof RevisionableStorageInterface) {
            $loaded = $entity_storage->loadMultipleRevisions(array_unique($revision_ids));
            foreach ($revision_ids as $delta => $id) {
              if (isset($loaded[$id])) {
                $targeted_entities[$delta] = $loaded[$id];
              }
            }
          }
        }
        // Remove the slots that did not resolve to an entity.
        $targeted_entities = array_filter($targeted_entities);

        // A preview must never be cached. Do this for a preview only. This
        // class replaces the include resolver for the whole site, so every
        // other request keeps the cacheability that core gives it.
        if ($in_preview) {
          foreach ($targeted_entities as $entity) {
            $entity->mergeCacheMaxAge(0);
          }
        }
        // CUSTOM MODIFICATION ENDS.
        $access_checked_entities = array_map(function (EntityInterface $entity) {
          return $this->entityAccessChecker->getAccessCheckedResourceObject($entity);
        }, $targeted_entities);
        $targeted_collection = new IncludedData(array_filter($access_checked_entities, function (ResourceIdentifierInterface $resource_object) {
          return !$resource_object->getResourceType()->isInternal();
        }));
        $includes = static::resolveIncludeTree($children, $targeted_collection, IncludedData::merge($includes, $targeted_collection), $in_preview);
      }
    }
    return $includes;
  }

}
