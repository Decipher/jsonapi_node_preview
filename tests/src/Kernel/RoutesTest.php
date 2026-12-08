<?php

namespace Drupal\Tests\jsonapi_node_preview\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests which preview routes the module defines.
 *
 * @group jsonapi_node_preview
 */
#[Group('jsonapi_node_preview')]
#[RunTestsInSeparateProcesses]
class RoutesTest extends KernelTestBase {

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
    'taxonomy',
    'serialization',
    'jsonapi',
    'jsonapi_node_preview',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->container->get('entity_type.manager')
      ->getStorage('taxonomy_vocabulary')
      ->create(['vid' => 'tags', 'name' => 'Tags'])
      ->save();
  }

  /**
   * Tests that every node bundle, and nothing else, has a preview route.
   */
  public function testPreviewRoutesForNodeBundlesOnly(): void {
    $this->container->get('router.builder')->rebuild();

    $preview_routes = [];
    foreach ($this->container->get('router.route_provider')->getAllRoutes() as $name => $route) {
      if (str_ends_with($name, '.individual.preview')) {
        $preview_routes[$name] = $route;
      }
    }
    ksort($preview_routes);

    $this->assertSame([
      'jsonapi.node--article.individual.preview',
      'jsonapi.node--page.individual.preview',
    ], array_keys($preview_routes));

    foreach (['article', 'page'] as $bundle) {
      $route = $preview_routes["jsonapi.node--$bundle.individual.preview"];
      $this->assertSame("/jsonapi/node/$bundle/{node_preview}/preview", $route->getPath());
      $this->assertSame(['GET'], $route->getMethods());
      $this->assertSame('{node_preview}', $route->getRequirement('_node_preview_access'));
      $this->assertSame('node_preview', $route->getOption('parameters')['node_preview']['type']);
      $this->assertSame("node--$bundle", $route->getDefault('resource_type'));
    }
  }

  /**
   * Tests that a node bundle added later gets a preview route.
   */
  public function testNewBundleGetsPreviewRoute(): void {
    NodeType::create(['type' => 'event', 'name' => 'Event'])->save();
    $this->container->get('router.builder')->rebuild();

    $route = $this->container->get('router.route_provider')
      ->getRouteByName('jsonapi.node--event.individual.preview');
    $this->assertSame('/jsonapi/node/event/{node_preview}/preview', $route->getPath());
  }

}
