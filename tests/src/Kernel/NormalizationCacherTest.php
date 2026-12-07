<?php

declare(strict_types=1);

namespace Drupal\Tests\jsonapi_node_preview\Kernel;

use Drupal\jsonapi\EventSubscriber\ResourceObjectNormalizationCacher;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;

/**
 * Tests that a preview never reads the saved node's cached normalization.
 *
 * @group jsonapi_node_preview
 */
#[Group('jsonapi_node_preview')]
#[RunTestsInSeparateProcesses]
class NormalizationCacherTest extends KernelTestBase {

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installConfig(['node', 'filter']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
  }

  /**
   * Tests that an uncacheable object skips the saved node's cache entry.
   */
  public function testUncacheableObjectSkipsTheCache(): void {
    $node = Node::create(['type' => 'article', 'title' => 'Saved title']);
    $node->save();

    $resource_type = $this->container->get('jsonapi.resource_type.repository')->get('node', 'article');
    $cacher = $this->container->get('jsonapi.normalization_cacher');
    $this->assertInstanceOf(ResourceObjectNormalizationCacher::class, $cacher);

    // Cache the saved node's normalization, as an ordinary request does.
    $saved = ResourceObject::createFromEntity($resource_type, $node);
    $cacher->saveOnTerminate($saved, [
      ResourceObjectNormalizationCacher::RESOURCE_CACHE_SUBSET_BASE => [],
      ResourceObjectNormalizationCacher::RESOURCE_CACHE_SUBSET_FIELDS => [],
    ]);
    $cacher->onTerminate(new TerminateEvent($this->container->get('http_kernel'), Request::create('/'), new Response()));
    $this->assertNotFalse($cacher->get($saved));

    // A preview of the same node has a max-age of 0.
    $node->setTitle('Preview title');
    $node->mergeCacheMaxAge(0);
    $preview = ResourceObject::createFromEntity($resource_type, $node);
    $this->assertSame(0, $preview->getCacheMaxAge());
    $this->assertFalse($cacher->get($preview));
  }

}
