<?php

declare(strict_types=1);

namespace Drupal\Tests\navigation\Unit;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Image\ImageFactory;
use Drupal\Core\Menu\LocalTaskManagerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\layout_builder\SectionStorage\SectionStorageManagerInterface;
use Drupal\navigation\EntityRouteHelper;
use Drupal\navigation\NavigationRenderer;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests the navigation renderer.
 */
#[CoversClass(NavigationRenderer::class)]
#[Group('navigation')]
class NavigationRendererTest extends UnitTestCase {

  /**
   * The request stack.
   */
  protected RequestStack $requestStack;

  /**
   * The ID of the node that the current route is for.
   */
  protected int $nodeId = 0;

  /**
   * The number of times that the local tasks were built.
   */
  protected int $builds = 0;

  /**
   * The navigation renderer.
   */
  protected NavigationRenderer $navigationRenderer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->requestStack = new RequestStack();

    $route_match = $this->createStub(RouteMatchInterface::class);
    $route_match->method('getRouteName')->willReturn('entity.node.canonical');

    $entity_route_helper = $this->createStub(EntityRouteHelper::class);
    $entity_route_helper->method('isContentEntityRoute')->willReturn(TRUE);

    // The local task manager is also a cacheable dependency.
    $local_task_manager = $this->createStubForIntersectionOfInterfaces([
      LocalTaskManagerInterface::class,
      CacheableDependencyInterface::class,
    ]);
    $local_task_manager->method('getCacheContexts')->willReturn([]);
    $local_task_manager->method('getCacheTags')->willReturn([]);
    $local_task_manager->method('getCacheMaxAge')->willReturn(Cache::PERMANENT);
    $local_task_manager->method('getLocalTasks')->willReturnCallback(function (string $route_name): array {
      $this->builds++;
      return [
        'tabs' => [
          'entity.node.edit_form' => [
            '#link' => [
              'title' => 'Edit',
              'url' => Url::fromRoute('entity.node.edit_form', ['node' => $this->nodeId]),
              'localized_options' => [],
            ],
            '#access' => AccessResult::allowed(),
          ],
        ],
        'route_name' => $route_name,
        'cacheability' => new CacheableMetadata(),
      ];
    });

    assert($local_task_manager instanceof LocalTaskManagerInterface);
    $this->navigationRenderer = new NavigationRenderer(
      $this->createStub(ConfigFactoryInterface::class),
      $this->createStub(ModuleHandlerInterface::class),
      $route_match,
      $local_task_manager,
      $this->createStub(ImageFactory::class),
      $this->createStub(FileUrlGeneratorInterface::class),
      $this->createStub(SectionStorageManagerInterface::class),
      $this->requestStack,
      $this->createStub(ModuleExtensionList::class),
      $this->createStub(AccountInterface::class),
      $entity_route_helper,
    );
  }

  /**
   * Tests that local tasks are built once per request.
   */
  public function testLocalTasksPerRequest(): void {
    $this->nodeId = 1;
    $this->requestStack->push(new Request());
    $this->assertSame(1, $this->getLinkedNodeId());
    $this->assertTrue($this->navigationRenderer->hasLocalTasks());
    $this->assertSame(1, $this->builds);
    $this->requestStack->pop();

    // The same service handles a request for another node.
    $this->nodeId = 2;
    $this->requestStack->push(new Request());
    $this->assertSame(2, $this->getLinkedNodeId());
    $this->assertSame(2, $this->builds);
  }

  /**
   * Tests that local tasks are available without a request.
   */
  public function testLocalTasksWithoutRequest(): void {
    $this->nodeId = 1;
    $this->assertSame(1, $this->getLinkedNodeId());
    $this->nodeId = 2;
    $this->assertSame(2, $this->getLinkedNodeId());
  }

  /**
   * Gets the ID of the node that the edit link in the local tasks is for.
   */
  protected function getLinkedNodeId(): int {
    $local_tasks = $this->navigationRenderer->getLocalTasks();
    return $local_tasks['page_actions']['entity.node.edit_form']['#link']['#url']->getRouteParameters()['node'];
  }

}
