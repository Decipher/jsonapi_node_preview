<?php

declare(strict_types=1);

namespace Drupal\Tests\jsonapi_node_preview\Kernel;

use Drupal\jsonapi_node_preview\Controller\EntityResource;
use Drupal\jsonapi_node_preview\IncludeResolver;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the module's services load on the installed core.
 *
 * @group jsonapi_node_preview
 */
#[Group('jsonapi_node_preview')]
#[RunTestsInSeparateProcesses]
class ServicesTest extends KernelTestBase {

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
   * Tests that the controller and the include resolver load.
   *
   * The controller extends core's JSON:API controller. A property that core
   * types and this module declares again without a type is a fatal error.
   */
  public function testServicesLoad(): void {
    $controller = $this->container->get('jsonapi_node_preview.entity_resource');
    $this->assertSame(EntityResource::class, $controller::class);
    $this->assertInstanceOf(IncludeResolver::class, $this->container->get('jsonapi.include_resolver'));
  }

}
