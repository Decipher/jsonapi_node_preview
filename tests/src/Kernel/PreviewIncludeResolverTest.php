<?php

declare(strict_types=1);

namespace Drupal\Tests\jsonapi_node_preview\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\Plugin\Field\FieldType\EntityReferenceItem;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\entity_composite_relationship_test\Entity\EntityTestCompositeRelationship;
use Drupal\entity_reference_revisions\EntityNeedsSaveInterface;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\jsonapi\JsonApiResource\ResourceObjectData;
use Drupal\jsonapi_node_preview\Routing\Routes;
use Drupal\jsonapi_node_preview_decorator_test\DecoratingIncludeResolver;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests that preview includes use the entities held in memory.
 *
 * A node preview holds unsaved entities. The include resolver must read those
 * entities from the field items. It must not load them from storage, because
 * storage holds the old values.
 *
 * @group jsonapi_node_preview
 *
 * @see \Drupal\jsonapi_node_preview\IncludeResolver
 */
#[Group('jsonapi_node_preview')]
#[RunTestsInSeparateProcesses]
class PreviewIncludeResolverTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'serialization',
    'jsonapi',
    'file',
    'entity_reference_revisions',
    'entity_test',
    'entity_composite_relationship_test',
    'jsonapi_node_preview',
  ];

  /**
   * The include resolver under test.
   *
   * This module's resolver, or the test module's decorator of it.
   *
   * @var \Drupal\jsonapi\IncludeResolver
   */
  protected $includeResolver;

  /**
   * The JSON:API resource type repository.
   *
   * @var \Drupal\jsonapi\ResourceType\ResourceTypeRepositoryInterface
   */
  protected $resourceTypeRepository;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('entity_test_composite');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'field', 'filter', 'node']);

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();

    $this->createStringField('entity_test_composite', 'entity_test_composite', 'field_text');
    $this->createCompositeField('field_body');
    $this->createCompositeField('field_nested', 'entity_test_composite', 'entity_test_composite');
    // A reference to an entity type that has no revisions.
    FieldStorageConfig::create([
      'field_name' => 'field_people',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'cardinality' => -1,
      'settings' => ['target_type' => 'user'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_people',
      'entity_type' => 'node',
      'bundle' => 'article',
    ])->save();
    // A revisioned reference to a shared entity, not a composite one.
    FieldStorageConfig::create([
      'field_name' => 'field_pinned',
      'entity_type' => 'node',
      'type' => 'entity_reference_revisions',
      'cardinality' => -1,
      'settings' => ['target_type' => 'node'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_pinned',
      'entity_type' => 'node',
      'bundle' => 'article',
    ])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_related',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'cardinality' => -1,
      'settings' => ['target_type' => 'node'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_related',
      'entity_type' => 'node',
      'bundle' => 'article',
    ])->save();

    // The resolver runs an access check on every included entity. Use an
    // administrator so the test measures the resolver, not access.
    $this->setUpCurrentUser([], [], TRUE);

    $this->includeResolver = $this->container->get('jsonapi.include_resolver');
    $this->resourceTypeRepository = $this->container->get('jsonapi.resource_type.repository');
  }

  /**
   * Tests that an edited composite entity is included with its unsaved text.
   */
  public function testEditedCompositeUsesInMemoryEntity(): void {
    $composite = EntityTestCompositeRelationship::create(['type' => 'entity_test_composite', 'field_text' => 'Original']);
    $composite->save();

    $node = Node::create([
      'type' => 'article',
      'title' => 'Test',
      'field_body' => [$composite],
    ]);
    $node->save();

    // Edit the composite entity without saving it, the way a preview does.
    $this->referenced($node->get('field_body'), 0)->set('field_text', 'Edited');

    $this->assertSame(['Edited'], $this->resolveTexts($node, 'field_body'));
  }

  /**
   * Tests that a composite entity which was never saved is included.
   *
   * A new composite entity has no target ID. It must not be dropped, and its
   * empty ID must never reach an entity storage query.
   */
  public function testNewCompositeIsIncluded(): void {
    $node = Node::create(['type' => 'article', 'title' => 'Test']);
    $node->save();

    $node->get('field_body')->appendItem(
      EntityTestCompositeRelationship::create(['type' => 'entity_test_composite', 'field_text' => 'Brand new'])
    );

    $this->assertSame(['Brand new'], $this->resolveTexts($node, 'field_body'));
  }

  /**
   * Tests that two unsaved composite entities are both included.
   *
   * Both have an empty target ID, so an implementation keyed on the target ID
   * keeps only one of them.
   */
  public function testTwoNewCompositesAreBothIncluded(): void {
    $node = Node::create(['type' => 'article', 'title' => 'Test']);
    $node->save();

    $node->get('field_body')->appendItem(EntityTestCompositeRelationship::create([
      'type' => 'entity_test_composite',
      'field_text' => 'First',
    ]));
    $node->get('field_body')->appendItem(EntityTestCompositeRelationship::create([
      'type' => 'entity_test_composite',
      'field_text' => 'Second',
    ]));

    $texts = $this->resolveTexts($node, 'field_body');
    sort($texts);
    $this->assertSame(['First', 'Second'], $texts);
  }

  /**
   * Tests that a saved composite entity and a new one are both included.
   *
   * This is the common editing case, and it mixes the in-memory path with the
   * storage fallback in a single field.
   */
  public function testMixedSavedAndNewComposites(): void {
    $composite = EntityTestCompositeRelationship::create(['type' => 'entity_test_composite', 'field_text' => 'Original']);
    $composite->save();

    $node = Node::create([
      'type' => 'article',
      'title' => 'Test',
      'field_body' => [$composite],
    ]);
    $node->save();

    $this->referenced($node->get('field_body'), 0)->set('field_text', 'Edited');
    $node->get('field_body')->appendItem(
      EntityTestCompositeRelationship::create(['type' => 'entity_test_composite', 'field_text' => 'Brand new'])
    );

    $texts = $this->resolveTexts($node, 'field_body');
    sort($texts);
    $this->assertSame(['Brand new', 'Edited'], $texts);
  }

  /**
   * Tests that a nested composite entity uses the in-memory entity.
   */
  public function testNestedCompositeUsesInMemoryEntity(): void {
    $child = EntityTestCompositeRelationship::create([
      'type' => 'entity_test_composite',
      'field_text' => 'Child original',
    ]);
    $child->save();

    $parent = EntityTestCompositeRelationship::create([
      'type' => 'entity_test_composite',
      'field_text' => 'Parent',
      'field_nested' => [$child],
    ]);
    $parent->save();

    $node = Node::create([
      'type' => 'article',
      'title' => 'Test',
      'field_body' => [$parent],
    ]);
    $node->save();

    $parent_in_memory = $this->referenced($node->get('field_body'), 0);
    $this->referenced($parent_in_memory->get('field_nested'), 0)->set('field_text', 'Child edited');

    $texts = $this->resolveTexts($node, 'field_body.field_nested');
    sort($texts);
    $this->assertSame(['Child edited', 'Parent'], $texts);
  }

  /**
   * Tests that a request which is not a preview reads from storage.
   *
   * This module replaces the jsonapi.include_resolver service for the whole
   * site, so ordinary requests must keep core behavior.
   */
  public function testNonPreviewReadsFromStorage(): void {
    $node = $this->createNodeWithRelated();
    $this->referenced($node->get('field_related'), 0)->set('title', 'Edited');

    // A preview uses the referenced node held in memory.
    $this->assertSame(['Edited'], $this->resolveTitles($node, 'field_related'));
    // Any other request loads it from storage. The saved value must win.
    $this->assertSame(['Original'], $this->resolveTitles($node, 'field_related', FALSE));
  }

  /**
   * Tests that an ordinary request is not forced to be uncacheable.
   *
   * The resolver sets a zero max-age so previews are never cached. That must
   * apply to previews only, because this service is replaced site wide.
   */
  public function testOrdinaryIncludesRemainCacheable(): void {
    $composite = EntityTestCompositeRelationship::create(['type' => 'entity_test_composite', 'field_text' => 'Original']);
    $composite->save();

    $node = Node::create([
      'type' => 'article',
      'title' => 'Test',
      'field_body' => [$composite],
    ]);
    $node->save();

    $includes = $this->resolve($node, 'field_body', FALSE);
    $this->assertGreaterThan(0, iterator_count($includes->getIterator()));

    foreach ($includes as $included) {
      if (!$included instanceof ResourceObject) {
        continue;
      }
      $this->assertNotSame(0, $included->getCacheMaxAge(), sprintf(
        'Included %s is uncacheable on an ordinary request.',
        $included->getResourceType()->getTypeName()
      ));
    }
  }

  /**
   * Tests that a preview response is never cached.
   */
  public function testPreviewIncludesAreUncacheable(): void {
    $composite = EntityTestCompositeRelationship::create(['type' => 'entity_test_composite', 'field_text' => 'Original']);
    $composite->save();

    $node = Node::create([
      'type' => 'article',
      'title' => 'Test',
      'field_body' => [$composite],
    ]);
    $node->save();

    $includes = $this->resolve($node, 'field_body');
    $this->assertGreaterThan(0, iterator_count($includes->getIterator()));

    foreach ($includes as $included) {
      if (!$included instanceof ResourceObject) {
        continue;
      }
      $this->assertSame(0, $included->getCacheMaxAge());
    }
  }

  /**
   * Tests that a non-default revision loads the right included revision.
   *
   * This is the wrong-revision-in-includes case. A node revision points at a
   * specific composite entity revision. The resolver must load that revision,
   * not the default one. This is not a preview: it exercises the site-wide
   * resolver on an ordinary revision request.
   */
  public function testNonDefaultRevisionLoadsCorrectCompositeRevision(): void {
    $composite = EntityTestCompositeRelationship::create([
      'type' => 'entity_test_composite',
      'field_text' => 'Revision one',
    ]);
    $composite->save();

    $node = Node::create([
      'type' => 'article',
      'title' => 'Test',
      'field_body' => [$composite],
    ]);
    $node->save();
    $first_vid = $node->getRevisionId();

    // Save a second revision with the composite entity text changed.
    $this->referenced($node->get('field_body'), 0)->set('field_text', 'Revision two');
    $node->setNewRevision(TRUE);
    $node->save();

    // Load the first revision and resolve its includes without preview. The
    // included composite entity must be the first revision, not the current
    // one.
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $old = $storage->loadRevision($first_vid);
    assert($old instanceof Node);
    $this->assertSame(['Revision one'], $this->resolveTexts($old, 'field_body', FALSE));

    // The current revision still resolves to the current composite entity.
    $this->assertSame(['Revision two'], $this->resolveTexts($node, 'field_body', FALSE));
  }

  /**
   * Tests a preview when another module decorates the include resolver.
   *
   * The test module decorates the service the way jsonapi_resources does. It
   * passes the include tree to this module's resolver, and cannot pass any
   * preview parameter. The resolver must still detect the preview.
   */
  public function testPreviewDetectedWhenDecorated(): void {
    $this->enableModules(['jsonapi_node_preview_decorator_test']);
    $this->includeResolver = $this->container->get('jsonapi.include_resolver');
    $this->assertInstanceOf(DecoratingIncludeResolver::class, $this->includeResolver);

    $node = $this->createNodeWithRelated();
    $this->referenced($node->get('field_related'), 0)->set('title', 'Edited');

    $this->assertSame(['Edited'], $this->resolveTitles($node, 'field_related'));
    $this->assertSame(['Original'], $this->resolveTitles($node, 'field_related', FALSE));
  }

  /**
   * Tests a preview after the node goes through the preview store.
   *
   * A preview is serialized into the private tempstore and read back. The
   * changed and new composite entities must survive that round trip.
   */
  public function testPreviewSurvivesSerialization(): void {
    $composite = EntityTestCompositeRelationship::create(['type' => 'entity_test_composite', 'field_text' => 'Original']);
    $composite->save();
    $node = Node::create(['type' => 'article', 'title' => 'Test', 'field_body' => [$composite]]);
    $node->save();

    // Change the composite entity the way the form does, and add a new one.
    $edited = $this->referenced($node->get('field_body'), 0);
    $edited->set('field_text', 'Edited');
    $this->assertInstanceOf(EntityNeedsSaveInterface::class, $edited);
    $edited->setNeedsSave(TRUE);
    $node->get('field_body')->appendItem(EntityTestCompositeRelationship::create([
      'type' => 'entity_test_composite',
      'field_text' => 'Brand new',
    ]));

    // Round trip through the serializer the tempstore uses.
    $serializer = $this->container->get('serialization.phpserialize');
    $node = $serializer->decode($serializer->encode($node));
    $this->assertSame(['Edited', 'Brand new'], $this->resolveTexts($node, 'field_body'));
  }

  /**
   * Tests that targets without revisions are all included in a preview.
   *
   * A file or a user has no revision id. Each one must still be collected on
   * its own, not under one shared key.
   */
  public function testTargetsWithoutRevisionsAreAllIncluded(): void {
    $first = $this->createUser([], 'first');
    $second = $this->createUser([], 'second');
    $node = Node::create(['type' => 'article', 'title' => 'Test', 'field_people' => [$first, $second]]);
    $node->save();

    foreach ([TRUE, FALSE] as $in_preview) {
      $names = [];
      foreach ($this->resolve($node, 'field_people', $in_preview) as $included) {
        if ($included instanceof ResourceObject) {
          $names[] = (string) $included->getField('name')->value;
        }
      }
      $this->assertSame(['first', 'second'], $names);
    }
  }

  /**
   * Tests a reference that pins an old revision of a shared entity.
   *
   * Only a composite entity, such as a paragraph, belongs to the revision its
   * parent points to. Any other target is included at its default revision,
   * as in core. Loading the old revision would need the 'view all revisions'
   * permission, and deny the include to ordinary users.
   */
  public function testPinnedSharedEntityIncludesDefaultRevision(): void {
    $target = Node::create(['type' => 'article', 'title' => 'One']);
    $target->save();
    $composite = EntityTestCompositeRelationship::create([
      'type' => 'entity_test_composite',
      'field_text' => 'Composite',
    ]);
    $composite->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'Test',
      'field_pinned' => [$target],
      'field_body' => [$composite],
    ]);
    $node->save();

    // The target gets a new default revision. The node still pins the old one.
    $target->setTitle('Two');
    $target->setNewRevision(TRUE);
    $target->save();

    // The user can view the node without 'view all revisions'. The test
    // composite entity has no access handler of its own, so viewing it needs
    // its admin permission.
    $this->setUpCurrentUser([], ['access content', 'administer entity_test composite relationship']);
    foreach ([FALSE, TRUE] as $in_preview) {
      $titles = [];
      $texts = [];
      foreach ($this->resolve($node, 'field_pinned,field_body', $in_preview) as $included) {
        $this->assertInstanceOf(ResourceObject::class, $included);
        if ($included->getResourceType()->getEntityTypeId() === 'node') {
          $titles[] = (string) $included->getField('title')->value;
        }
        else {
          $texts[] = (string) $included->getField('field_text')->value;
        }
      }
      $this->assertSame(['Two'], $titles);
      $this->assertSame(['Composite'], $texts);
    }
  }

  /**
   * Tests that a target referenced many times is resolved once.
   *
   * Core collects unique ids before it checks access and recurses. Repeats
   * must not reach that work, or a repeated relationship path grows
   * exponentially with its depth.
   */
  public function testRepeatedTargetIsResolvedOnce(): void {
    $target = Node::create(['type' => 'article', 'title' => 'Target']);
    $target->save();
    $node = Node::create([
      'type' => 'article',
      'title' => 'Test',
      'field_related' => [$target, $target, $target],
    ]);
    $node->save();

    $resource_type = $this->resourceTypeRepository->get('node', $node->bundle());
    $data = new ResourceObjectData([ResourceObject::createFromEntity($resource_type, $node)], 1);
    // Call the include tree directly. resolve() removes duplicates at the
    // end, which would hide repeats from the traversal.
    $method = new \ReflectionMethod($this->includeResolver, 'resolveIncludeTree');

    foreach ([TRUE, FALSE] as $is_preview) {
      $this->pushRequest($is_preview);
      $included = $method->invoke($this->includeResolver, ['field_related' => []], $data);
      $this->popRequest();
      $this->assertCount(1, iterator_to_array($included->getIterator(), FALSE));
    }
  }

  /**
   * Tests that every node preview route carries the preview flag.
   *
   * The resolver reads the flag from the request. The flag reaches the
   * request as a default of the matched route.
   */
  public function testPreviewRoutesAreFlagged(): void {
    $this->container->get('router.builder')->rebuild();
    $route_provider = $this->container->get('router.route_provider');

    $route = $route_provider->getRouteByName('jsonapi.node--article.individual.preview');
    $this->assertTrue($route->getDefault(Routes::PREVIEW_ROUTE_FLAG_KEY));

    $route = $route_provider->getRouteByName('jsonapi.node--article.individual');
    $this->assertNull($route->getDefault(Routes::PREVIEW_ROUTE_FLAG_KEY));
  }

  /**
   * Tests the preview controller with a request built by hand.
   *
   * The controller calls core's getIncludes(), which is internal. This test
   * fails if that method changes in a way the controller does not follow.
   */
  public function testControllerIncludesUnsavedEntities(): void {
    $composite = EntityTestCompositeRelationship::create(['type' => 'entity_test_composite', 'field_text' => 'Original']);
    $composite->save();
    $node = Node::create(['type' => 'article', 'title' => 'Test', 'field_body' => [$composite]]);
    $node->save();

    $this->referenced($node->get('field_body'), 0)->set('field_text', 'Edited');
    $node->get('field_body')->appendItem(EntityTestCompositeRelationship::create([
      'type' => 'entity_test_composite',
      'field_text' => 'Brand new',
    ]));

    $request = Request::create('/jsonapi/node/article/' . $node->uuid() . '/preview', 'GET', ['include' => 'field_body']);
    $request->attributes->set(Routes::PREVIEW_ROUTE_FLAG_KEY, TRUE);
    $this->container->get('request_stack')->push($request);
    try {
      $controller = $this->container->get('jsonapi_node_preview.entity_resource');
      $response = $controller->getIndividualNodePreview($node, $request);
    }
    finally {
      $this->popRequest();
    }

    $texts = [];
    foreach ($response->getResponseData()->getIncludes() as $included) {
      $this->assertInstanceOf(ResourceObject::class, $included);
      $texts[] = (string) $included->getField('field_text')->value;
    }
    $this->assertSame(['Edited', 'Brand new'], $texts);
  }

  /**
   * Pushes a request onto the request stack.
   *
   * @param bool $is_preview
   *   TRUE to flag the request the way a node preview route does.
   */
  protected function pushRequest(bool $is_preview): void {
    $request = Request::create('/');
    if ($is_preview) {
      $request->attributes->set(Routes::PREVIEW_ROUTE_FLAG_KEY, TRUE);
    }
    $this->container->get('request_stack')->push($request);
  }

  /**
   * Pops the pushed request.
   */
  protected function popRequest(): void {
    $this->container->get('request_stack')->pop();
  }

  /**
   * Creates an article that references another saved article.
   *
   * @return \Drupal\node\Entity\Node
   *   The article. Its field_related references an article titled 'Original'.
   */
  protected function createNodeWithRelated(): Node {
    $related = Node::create(['type' => 'article', 'title' => 'Original']);
    $related->save();
    $node = Node::create(['type' => 'article', 'title' => 'Test', 'field_related' => [$related]]);
    $node->save();
    return $node;
  }

  /**
   * Returns the title of every included node.
   *
   * @param \Drupal\node\Entity\Node $node
   *   The node to resolve includes for.
   * @param string $include
   *   The JSON:API include parameter.
   * @param bool $in_preview
   *   TRUE to resolve during a node preview request.
   *
   * @return string[]
   *   The title of each included node.
   */
  protected function resolveTitles(Node $node, string $include, bool $in_preview = TRUE): array {
    $titles = [];
    foreach ($this->resolve($node, $include, $in_preview) as $included) {
      if ($included instanceof ResourceObject && $included->getResourceType()->getEntityTypeId() === 'node') {
        $titles[] = (string) $included->getField('title')->value;
      }
    }
    return $titles;
  }

  /**
   * Resolves includes for a node.
   *
   * @param \Drupal\node\Entity\Node $node
   *   The node to resolve includes for.
   * @param string $include
   *   The JSON:API include parameter.
   * @param bool $in_preview
   *   TRUE to resolve during a node preview request.
   *
   * @return \Drupal\jsonapi\JsonApiResource\IncludedData
   *   The resolved includes.
   */
  protected function resolve(Node $node, string $include, bool $in_preview = TRUE) {
    $resource_type = $this->resourceTypeRepository->get('node', $node->bundle());
    $resource_object = ResourceObject::createFromEntity($resource_type, $node);
    $this->pushRequest($in_preview);
    try {
      return $this->includeResolver->resolve($resource_object, $include);
    }
    finally {
      $this->popRequest();
    }
  }

  /**
   * Returns the text of every included composite entity.
   *
   * @param \Drupal\node\Entity\Node $node
   *   The node to resolve includes for.
   * @param string $include
   *   The JSON:API include parameter.
   * @param bool $in_preview
   *   TRUE to resolve during a node preview request.
   *
   * @return string[]
   *   The field_text value of each included composite entity.
   */
  protected function resolveTexts(Node $node, string $include, bool $in_preview = TRUE): array {
    $texts = [];
    foreach ($this->resolve($node, $include, $in_preview) as $included) {
      if ($included instanceof ResourceObject && $included->getResourceType()->getEntityTypeId() === 'entity_test_composite') {
        $texts[] = (string) $included->getField('field_text')->value;
      }
    }
    return $texts;
  }

  /**
   * Returns the entity that a reference field item holds.
   *
   * This reads the computed 'entity' property. In a preview the property holds
   * the entity with the changes that are not saved.
   *
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface> $list
   *   The reference field item list.
   * @param int $delta
   *   The item delta.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface
   *   The referenced entity.
   */
  protected function referenced(FieldItemListInterface $list, int $delta): ContentEntityInterface {
    $item = $list->get($delta);
    assert($item instanceof EntityReferenceItem);
    $entity = $item->get('entity')->getValue();
    assert($entity instanceof ContentEntityInterface);
    return $entity;
  }

  /**
   * Adds a string field to an entity bundle.
   */
  protected function createStringField(string $entity_type, string $bundle, string $field_name): void {
    FieldStorageConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type,
      'type' => 'string',
    ])->save();
    FieldConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type,
      'bundle' => $bundle,
      'label' => $field_name,
    ])->save();
  }

  /**
   * Adds an unlimited composite entity reference field to an entity bundle.
   */
  protected function createCompositeField(string $field_name, string $entity_type = 'node', string $bundle = 'article'): void {
    FieldStorageConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type,
      'type' => 'entity_reference_revisions',
      'settings' => ['target_type' => 'entity_test_composite'],
      'cardinality' => FieldStorageConfig::CARDINALITY_UNLIMITED,
    ])->save();
    FieldConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type,
      'bundle' => $bundle,
      'label' => $field_name,
      'settings' => [
        'handler' => 'default:entity_test_composite',
      ],
    ])->save();
  }

}
