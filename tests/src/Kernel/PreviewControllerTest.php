<?php

namespace Drupal\Tests\jsonapi_node_preview\Kernel;

use Drupal\jsonapi\Exception\EntityAccessDeniedHttpException;
use Drupal\jsonapi\JsonApiResource\IncludedData;
use Drupal\jsonapi\JsonApiResource\LabelOnlyResourceObject;
use Drupal\jsonapi\JsonApiResource\NullIncludedData;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\jsonapi\JsonApiResource\ResourceObjectData;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\field\Traits\EntityReferenceFieldCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the preview controller and include resolver in the test process.
 *
 * The functional tests reach this code through the web server, which code
 * coverage does not measure. These tests call it directly.
 *
 * @group jsonapi_node_preview
 */
#[Group('jsonapi_node_preview')]
#[RunTestsInSeparateProcesses]
class PreviewControllerTest extends KernelTestBase {

  use EntityReferenceFieldCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'filter',
    'text',
    'node',
    'serialization',
    'jsonapi',
    'jsonapi_node_preview',
  ];

  /**
   * The node being previewed.
   *
   * @var \Drupal\node\NodeInterface
   */
  protected NodeInterface $node;

  /**
   * The node the saved reference field points at.
   *
   * @var \Drupal\node\NodeInterface
   */
  protected NodeInterface $savedTarget;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['node', 'filter']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->createEntityReferenceField('node', 'article', 'field_related', 'Related', 'node');

    // User 1 bypasses access checks, so take that id before the tests create
    // the users they need.
    $this->createUser();
    $author = $this->createUser();

    $this->savedTarget = $this->createNode('article', 'Saved target', $author->id());
    $this->node = $this->createNode('article', 'Saved title', $author->id(), $this->savedTarget);
  }

  /**
   * Creates and saves a node.
   *
   * @param string $type
   *   The node type.
   * @param string $title
   *   The title.
   * @param int|string $uid
   *   The author's user id.
   * @param \Drupal\node\NodeInterface|null $related
   *   The node for field_related to point at, if any.
   * @param bool $published
   *   Whether the node is published.
   *
   * @return \Drupal\node\NodeInterface
   *   The saved node.
   */
  protected function createNode($type, $title, $uid, ?NodeInterface $related = NULL, $published = TRUE) {
    $values = [
      'type' => $type,
      'title' => $title,
      'uid' => $uid,
      'status' => $published,
    ];
    if ($related) {
      $values['field_related'] = $related;
    }
    $node = Node::create($values);
    $node->save();
    return $node;
  }

  /**
   * Gets a preview from the module's controller.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node as the edit form holds it.
   * @param string|null $include
   *   The include parameter, if any.
   *
   * @return \Drupal\jsonapi\ResourceResponse
   *   The response.
   */
  protected function getPreview(NodeInterface $node, $include = NULL) {
    $query = $include ? ['include' => $include] : [];
    $request = Request::create('/jsonapi/node/article/' . $node->uuid() . '/preview', 'GET', $query);
    $this->pushRequest($request);
    return $this->container->get('jsonapi_node_preview.entity_resource')->getIndividualNodePreview($node, $request);
  }

  /**
   * Makes a request the current one, with the test's session.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   */
  protected function pushRequest(Request $request) {
    $request_stack = $this->container->get('request_stack');
    $request->setSession($request_stack->getCurrentRequest()->getSession());
    $request_stack->push($request);
  }

  /**
   * Gets the labels of the included entities in a response.
   *
   * @param \Drupal\jsonapi\ResourceResponse $response
   *   The response.
   *
   * @return string[]
   *   The labels, keyed by "type:id".
   */
  protected function getIncludedLabels($response) {
    $labels = [];
    foreach ($response->getResponseData()->getIncludes() as $included) {
      if ($included instanceof ResourceObject) {
        $labels[$included->getTypeName() . ':' . $included->getId()] = $included->getField('title')?->value;
      }
    }
    return $labels;
  }

  /**
   * Tests that a preview serves the unsaved values and is never cached.
   */
  public function testPreviewServesUnsavedValues(): void {
    $this->setUpCurrentUser([], ['access content']);
    $this->node->setTitle('Unsaved title');

    $response = $this->getPreview($this->node);
    $data = $response->getResponseData()->getData();
    $this->assertCount(1, $data);
    $this->assertSame('Unsaved title', $data->getIterator()->current()->getField('title')->value);
    $this->assertSame(0, $data->getIterator()->current()->getCacheMaxAge());
    $this->assertInstanceOf(NullIncludedData::class, $response->getResponseData()->getIncludes());
  }

  /**
   * Tests that a user who cannot view the previewed node is refused.
   */
  public function testPreviewWithoutViewAccess(): void {
    $this->setUpCurrentUser([], ['access content']);
    $this->node->setUnpublished();

    $this->expectException(EntityAccessDeniedHttpException::class);
    $this->getPreview($this->node);
  }

  /**
   * Tests that a preview includes the reference the edit form holds.
   */
  public function testPreviewIncludesUnsavedReference(): void {
    $this->setUpCurrentUser([], ['access content']);
    $preview_target = $this->createNode('article', 'Preview target', $this->node->getOwnerId());
    $this->node->set('field_related', $preview_target);

    $labels = $this->getIncludedLabels($this->getPreview($this->node, 'field_related'));
    $this->assertSame([
      'node--article:' . $preview_target->uuid() => 'Preview target',
    ], $labels);
  }

  /**
   * Tests that an ordinary request loads the stored reference.
   */
  public function testOrdinaryIncludeLoadsStoredReference(): void {
    $this->setUpCurrentUser([], ['access content']);
    $resource_type = $this->container->get('jsonapi.resource_type.repository')->get('node', 'article');
    $node = Node::load($this->node->id());
    $data = new ResourceObjectData([ResourceObject::createFromEntity($resource_type, $node)], 1);

    $this->pushRequest(Request::create('/jsonapi/node/article/' . $node->uuid()));
    $includes = $this->container->get('jsonapi.include_resolver')->resolve($data, 'field_related');
    $this->assertInstanceOf(IncludedData::class, $includes);
    $this->assertSame([$this->savedTarget->uuid()], array_map(
      fn ($included) => $included->getId(),
      $includes->toArray()
    ));
    // The include resolver marks every included entity as uncacheable.
    $this->assertSame(0, $includes->toArray()[0]->getCacheMaxAge());
  }

  /**
   * Gets the relationship fields refused in a response.
   *
   * @param \Drupal\jsonapi\ResourceResponse $response
   *   The response.
   *
   * @return string[]
   *   The public names of the refused relationship fields.
   */
  protected function getRefusedRelationships($response) {
    $fields = [];
    foreach ($response->getResponseData()->getOmissions() as $exception) {
      $fields[] = $exception->getError()['relationship_field'];
    }
    return array_values(array_filter($fields));
  }

  /**
   * Tests nested includes through targets the user cannot fully see.
   */
  public function testNestedIncludesSkipWhatTheUserCannotSee(): void {
    $this->setUpCurrentUser([], ['access content']);
    // A page has no field_related, so the second level skips it.
    $page = $this->createNode('page', 'Page', $this->node->getOwnerId());
    // The user cannot view an unpublished node, so the second level skips it.
    $unpublished = $this->createNode('article', 'Unpublished', $this->node->getOwnerId(), NULL, FALSE);
    $this->node->set('field_related', [$page, $unpublished]);

    $response = $this->getPreview($this->node, 'field_related.field_related,uid.roles');
    $included = [];
    foreach ($response->getResponseData()->getIncludes() as $resource_object) {
      $included[$resource_object->getId()] = get_class($resource_object);
    }
    $this->assertArrayHasKey($page->uuid(), $included);
    $this->assertArrayNotHasKey($unpublished->uuid(), $included);
    // The user can only see the author's label, so its roles are refused.
    $this->assertSame(LabelOnlyResourceObject::class, $included[$this->node->getOwner()->uuid()]);
    $this->assertSame(['roles'], $this->getRefusedRelationships($response));
  }

  /**
   * Tests that a relationship field the user cannot view is refused.
   */
  public function testRelationshipFieldWithoutViewAccess(): void {
    // Only user administrators can view a user's roles.
    $this->setUpCurrentUser([], ['access content', 'access user profiles']);

    $response = $this->getPreview($this->node, 'uid.roles');
    $included = [];
    foreach ($response->getResponseData()->getIncludes() as $resource_object) {
      $included[$resource_object->getId()] = get_class($resource_object);
    }
    $this->assertSame(ResourceObject::class, $included[$this->node->getOwner()->uuid()]);
    $this->assertSame(['roles'], $this->getRefusedRelationships($response));
  }

}
