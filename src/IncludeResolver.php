<?php

namespace Drupal\jsonapi_node_preview;

use Drupal\jsonapi\IncludeResolver as BaseIncludeResolver;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\TypedData\DataReferenceDefinitionInterface;
use Drupal\jsonapi\Access\EntityAccessChecker;
use Drupal\jsonapi\Exception\EntityAccessDeniedHttpException;
use Drupal\jsonapi\JsonApiResource\Data;
use Drupal\jsonapi\JsonApiResource\IncludedData;
use Drupal\jsonapi\JsonApiResource\LabelOnlyResourceObject;
use Drupal\jsonapi\JsonApiResource\ResourceIdentifierInterface;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\jsonapi_node_preview\Routing\Routes;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Resolves included resources for an entity or collection of entities.
 *
 * Overwrites Drupal\jsonapi\IncludeResolver so that a node preview includes
 * the referenced entities held in memory, with the changes that are not saved.
 *
 * @see \Drupal\jsonapi\IncludeResolver
 */
class IncludeResolver extends BaseIncludeResolver {

  /**
   * The request stack.
   *
   * @var \Symfony\Component\HttpFoundation\RequestStack
   */
  protected $requestStack;

  /**
   * Constructs a new IncludeResolver.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\jsonapi\Access\EntityAccessChecker $entity_access_checker
   *   The entity access checker.
   * @param \Symfony\Component\HttpFoundation\RequestStack $request_stack
   *   The request stack.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, EntityAccessChecker $entity_access_checker, RequestStack $request_stack) {
    parent::__construct($entity_type_manager, $entity_access_checker);
    $this->requestStack = $request_stack;
  }

  /**
   * Tells whether the current request is a node preview request.
   *
   * This module flags its preview routes with a route default, which becomes
   * a request attribute. Reading it here, not from a parameter, keeps
   * previews working when another module decorates this service, as
   * jsonapi_resources does.
   *
   * @see \Drupal\jsonapi_node_preview\Routing\Routes::routes()
   */
  protected function isPreviewRequest(): bool {
    $request = $this->requestStack->getCurrentRequest();
    return $request !== NULL && (bool) $request->attributes->get(Routes::PREVIEW_ROUTE_FLAG_KEY);
  }

  /**
   * {@inheritdoc}
   *
   * Overwrites Drupal\jsonapi\IncludeResolver::resolveIncludeTree() so a
   * node preview resolves its includes from the entities held in memory. Due
   * to IncludeResolver::resolveIncludeTree() being marked internal, keep in
   * sync with that method whenever it changes.
   *
   * Search for "// CUSTOM MODIFICATION" to easily keep track of changed lines
   * in this method.
   *
   * @throws \Drupal\Core\TypedData\Exception\MissingDataException
   */
  protected function resolveIncludeTree(array $include_tree, Data $data, ?Data $includes = NULL) {
    // CUSTOM MODIFICATION STARTS.
    $in_preview = $this->isPreviewRequest();
    // CUSTOM MODIFICATION ENDS.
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
        // CUSTOM MODIFICATION STARTS.
        // A revisioned reference, such as one from entity_reference_revisions,
        // stores a target revision id. Check for that property, so this module
        // needs no class from another module.
        $is_revision = $field_list->getFieldDefinition()->getFieldStorageDefinition()->getPropertyDefinition('target_revision_id') !== NULL;
        // CUSTOM MODIFICATION ENDS.
        foreach ($field_list as $field_item) {
          if (!($field_item->getDataDefinition()->getPropertyDefinition('entity') instanceof DataReferenceDefinitionInterface)) {
            continue;
          }

          if (!($field_item->entity instanceof EntityInterface)) {
            continue;
          }

          // Support entity reference fields that don't have the referenced
          // target type stored in settings.
          // CUSTOM MODIFICATION STARTS.
          // $references[$field_item->entity->getEntityTypeId()][] = $field_item->get($field_item::mainPropertyName())->getValue();
          $entity = $field_item->entity;
          $target_type = $entity->getEntityTypeId();
          // Decide whether to use the entity the field item holds, or to load
          // the target by id as core does.
          // - A new entity has no id, so use the entity.
          // - A revisioned reference to a composite entity, such as a
          //   paragraph, holds the revision that its parent points to. A
          //   composite entity belongs to its parent, so that revision is the
          //   right one, and in a preview it has the changes that are not
          //   saved.
          // - A revisioned reference to any other entity may pin an old
          //   revision of a shared entity. Load it by id, so the default
          //   revision is included, as in core.
          // - A plain reference holds the default revision. In a preview, use
          //   the entity, which has the changes that are not saved.
          $composite = $is_revision && $entity->getEntityType()->get('entity_revision_parent_id_field');
          if ($entity->isNew() || ($is_revision ? $composite : $in_preview)) {
            if ($entity->isNew()) {
              // An entity that is not saved yet has no id. Keep each one apart.
              $key = 'new:' . spl_object_id($entity);
            }
            elseif ($entity instanceof RevisionableInterface) {
              $key = 'revision:' . $entity->getRevisionId();
            }
            else {
              $key = 'id:' . $entity->id();
            }
            $target = $entity;
          }
          else {
            $target = $field_item->get($field_item::mainPropertyName())->getValue();
            $key = 'id:' . $target;
          }
          // Core collects unique ids. Do the same, so a target referenced many
          // times is checked and traversed once. Items with the same key point
          // at the same revision, so keeping one of them is enough.
          $references[$target_type][$key] ??= $target;
          // CUSTOM MODIFICATION ENDS.
        }
      }
      // CUSTOM MODIFICATION STARTS.
      // foreach ($references as $target_type => $ids) {
      //   $entity_storage = $this->entityTypeManager->getStorage($target_type);
      //   $targeted_entities = $entity_storage->loadMultiple(array_unique($ids));
      foreach ($references as $target_type => $targets) {
        // Load the ids in one query, as core does. Keep the entities that were
        // collected as they are. Keep the field order.
        $ids = array_filter($targets, 'is_scalar');
        $loaded = $ids ? $this->entityTypeManager->getStorage($target_type)->loadMultiple(array_unique($ids)) : [];
        $targeted_entities = [];
        foreach ($targets as $key => $target) {
          if ($target instanceof EntityInterface) {
            $targeted_entities[$key] = $target;
          }
          elseif (isset($loaded[$target])) {
            $targeted_entities[$key] = $loaded[$target];
          }
        }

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
        $includes = static::resolveIncludeTree($children, $targeted_collection, IncludedData::merge($includes, $targeted_collection));
      }
    }
    return $includes;
  }

}
