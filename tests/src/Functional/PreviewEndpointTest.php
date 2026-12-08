<?php

namespace Drupal\Tests\jsonapi_node_preview\Functional;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Uuid\Php as Uuid;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\field\Traits\EntityReferenceFieldCreationTrait;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the preview endpoint over HTTP.
 *
 * Each test previews a node through the node edit form, the same way an
 * editor does. Core keeps the form state in the private tempstore. The
 * endpoint must then serve that unsaved state.
 *
 * @group jsonapi_node_preview
 */
#[Group('jsonapi_node_preview')]
#[RunTestsInSeparateProcesses]
class PreviewEndpointTest extends BrowserTestBase {

  use EntityReferenceFieldCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node',
    'jsonapi',
    'jsonapi_node_preview',
    'dynamic_page_cache',
    'page_cache',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * A user who can edit, and so preview, any article.
   *
   * @var \Drupal\user\UserInterface
   */
  protected UserInterface $editor;

  /**
   * The node the editor previews.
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
   * The node the previewed reference field points at.
   *
   * @var \Drupal\node\NodeInterface
   */
  protected NodeInterface $previewTarget;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->drupalCreateContentType(['type' => 'article', 'name' => 'Article']);
    $this->createEntityReferenceField('node', 'article', 'field_related', 'Related', 'node');
    $this->container->get('entity_display.repository')
      ->getFormDisplay('node', 'article')
      ->setComponent('field_related', ['type' => 'entity_reference_autocomplete'])
      ->save();
    // JSON:API builds its routes from the bundles, so add the new ones.
    $this->container->get('router.builder')->rebuild();

    $this->savedTarget = $this->drupalCreateNode([
      'type' => 'article',
      'title' => 'Saved target',
    ]);
    $this->previewTarget = $this->drupalCreateNode([
      'type' => 'article',
      'title' => 'Preview target',
    ]);
    $this->node = $this->drupalCreateNode([
      'type' => 'article',
      'title' => 'Saved title',
      'field_related' => [$this->savedTarget],
    ]);

    $this->editor = $this->drupalCreateUser([
      'access content',
      'edit any article content',
    ]);
  }

  /**
   * Tests that the preview serves the unsaved form state.
   */
  public function testPreviewReturnsUnsavedValues(): void {
    $this->drupalLogin($this->editor);
    $uuid = $this->preview('Preview title');
    $this->assertSame($this->node->uuid(), $uuid);

    $document = $this->getPreview($uuid);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSame('node--article', $document['data']['type']);
    $this->assertSame($uuid, $document['data']['id']);
    $this->assertSame('Preview title', $document['data']['attributes']['title']);
    $this->assertSame(
      $this->previewTarget->uuid(),
      $document['data']['relationships']['field_related']['data']['id'],
    );
  }

  /**
   * Tests that a sparse fieldset applies to the preview.
   */
  public function testPreviewSupportsFields(): void {
    $this->drupalLogin($this->editor);
    $uuid = $this->preview('Preview title');

    $document = $this->getPreview($uuid, [
      'fields' => ['node--article' => 'title,field_related'],
    ]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSame(['title'], array_keys($document['data']['attributes']));
    $this->assertSame('Preview title', $document['data']['attributes']['title']);
    $this->assertSame(['field_related'], array_keys($document['data']['relationships']));
  }

  /**
   * Tests that a reference changed in the preview is included.
   *
   * The saved node points at one node and the preview at another. The
   * include must follow the preview.
   */
  public function testPreviewSupportsInclude(): void {
    $this->drupalLogin($this->editor);
    $uuid = $this->preview('Preview title');

    $document = $this->getPreview($uuid, ['include' => 'field_related']);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertCount(1, $document['included']);
    $this->assertSame($this->previewTarget->uuid(), $document['included'][0]['id']);
    $this->assertSame('Preview target', $document['included'][0]['attributes']['title']);
  }

  /**
   * Tests that a UUID nobody has previewed is a JSON:API 404.
   */
  public function testNeverPreviewedUuidIsNotFound(): void {
    $this->drupalLogin($this->editor);

    // The UUID of a saved node that has not been previewed.
    $this->getPreview($this->node->uuid());
    $this->assertJsonApiError(404);

    // A UUID that matches no node at all.
    $this->getPreview((new Uuid())->generate());
    $this->assertJsonApiError(404);
  }

  /**
   * Tests that a user without preview access cannot read the preview.
   */
  public function testUserWithoutPreviewAccess(): void {
    $this->drupalLogin($this->editor);
    $uuid = $this->preview('Preview title');

    // A user who may view the node but not edit it gets the 404 that the
    // README documents.
    $this->drupalLogin($this->drupalCreateUser(['access content']));
    $this->getPreview($uuid);
    $this->assertJsonApiError(404);

    // The preview is still in the editor's tempstore, but the editor may no
    // longer update the node. Core's preview access check then denies the
    // request, so this is a 403 and not a 404.
    $this->drupalLogin($this->editor);
    $roles = $this->editor->getRoles(TRUE);
    $role = Role::load(reset($roles));
    $role->revokePermission('edit any article content')->save();

    $this->getPreview($uuid);
    $this->assertJsonApiError(403);
  }

  /**
   * Tests that a preview is private to the user who made it.
   *
   * This covers another editor and an anonymous user.
   */
  public function testOtherUsersCannotReadThePreview(): void {
    $this->drupalLogin($this->editor);
    $uuid = $this->preview('Preview title');

    // Another editor may preview the node, but core keeps each preview in a
    // private tempstore, so this one does not exist for them.
    $this->drupalLogin($this->drupalCreateUser([
      'access content',
      'edit any article content',
    ]));
    $this->getPreview($uuid);
    $this->assertJsonApiError(404);

    $this->drupalLogout();
    $this->getPreview($uuid);
    $this->assertJsonApiError(404);
  }

  /**
   * Tests that a preview is never cached, and never leaks into the resource.
   */
  public function testPreviewIsNotCached(): void {
    $this->drupalLogin($this->editor);
    $resource_url = 'jsonapi/node/article/' . $this->node->uuid();

    // Warm every cache with the saved node first.
    $this->assertSame('Saved title', $this->getJsonApi($resource_url)['data']['attributes']['title']);

    $uuid = $this->preview('First preview');
    $this->assertSame('First preview', $this->getPreview($uuid)['data']['attributes']['title']);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'UNCACHEABLE (poor cacheability)');
    $this->assertSession()->responseHeaderNotContains('Cache-Control', 'public');

    // A second preview of the same node must not be served from a cache.
    $this->preview('Second preview');
    $this->assertSame('Second preview', $this->getPreview($uuid)['data']['attributes']['title']);

    // The ordinary resource must still serve the saved node.
    $document = $this->getJsonApi($resource_url);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSame('Saved title', $document['data']['attributes']['title']);
    $this->assertSame(
      $this->savedTarget->uuid(),
      $document['data']['relationships']['field_related']['data']['id'],
    );

    // So must the resource with its include, which goes through this module's
    // include resolver.
    $document = $this->getJsonApi($resource_url, ['include' => 'field_related']);
    $this->assertSame('Saved target', $document['included'][0]['attributes']['title']);

    // And so must an anonymous request, which the page cache can serve.
    $this->drupalLogout();
    $this->container->get('entity_type.manager')
      ->getStorage('user_role')
      ->load('anonymous')
      ->grantPermission('access content')
      ->save();
    $this->assertSame('Saved title', $this->getJsonApi($resource_url)['data']['attributes']['title']);
  }

  /**
   * Previews the node through its edit form.
   *
   * @param string $title
   *   The unsaved title to preview.
   *
   * @return string
   *   The UUID from the preview URL.
   */
  protected function preview(string $title): string {
    $this->drupalGet($this->node->toUrl('edit-form'));
    $this->submitForm([
      'title[0][value]' => $title,
      'field_related[0][target_id]' => sprintf('%s (%d)', $this->previewTarget->label(), $this->previewTarget->id()),
    ], 'Preview');
    $this->assertSession()->statusCodeEquals(200);

    $matches = [];
    $this->assertSame(1, preg_match('@/node/preview/([0-9a-f-]{36})/@', $this->getUrl(), $matches), 'The preview page opened.');
    return $matches[1];
  }

  /**
   * Requests the preview endpoint for a UUID.
   *
   * @param string $uuid
   *   The node UUID.
   * @param array $query
   *   The query string.
   *
   * @return array
   *   The decoded JSON:API document.
   */
  protected function getPreview(string $uuid, array $query = []): array {
    return $this->getJsonApi("jsonapi/node/article/$uuid/preview", $query);
  }

  /**
   * Requests a JSON:API path.
   *
   * @param string $path
   *   The path.
   * @param array $query
   *   The query string.
   *
   * @return array
   *   The decoded JSON:API document.
   */
  protected function getJsonApi(string $path, array $query = []): array {
    $body = $this->drupalGet($path, ['query' => $query], ['Accept' => 'application/vnd.api+json']);
    $document = Json::decode($body);
    $this->assertIsArray($document, sprintf('%s returned a JSON document: %s', $path, $body));
    return $document;
  }

  /**
   * Asserts that the last response is a JSON:API error.
   *
   * @param int $status
   *   The expected HTTP status code.
   */
  protected function assertJsonApiError(int $status): void {
    $this->assertSession()->statusCodeEquals($status);
    $this->assertSession()->responseHeaderContains('Content-Type', 'application/vnd.api+json');
    $document = Json::decode($this->getSession()->getPage()->getContent());
    $this->assertSame((string) $status, (string) $document['errors'][0]['status']);
  }

}
