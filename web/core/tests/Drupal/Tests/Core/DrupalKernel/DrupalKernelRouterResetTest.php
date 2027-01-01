<?php

declare(strict_types=1);

namespace Drupal\Tests\Core\DrupalKernel;

use Drupal\Core\Path\CurrentPathStack;
use Drupal\Core\Routing\RequestContext;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\Routing\Router;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests that the router keeps nothing for the next request.
 */
#[CoversClass(Router::class)]
#[Group('DrupalKernel')]
class DrupalKernelRouterResetTest extends UnitTestCase {

  /**
   * Tests that the router is reattached to the shared request context.
   */
  public function testResetRouterContext(): void {
    $shared_context = new RequestContext();
    $router = new Router($this->createStub(RouteProviderInterface::class), new CurrentPathStack(new RequestStack()));
    $router->setContext($shared_context);
    // A context that PathValidator left behind for a GET request.
    $router->setContext(new RequestContext());
    $allow = new \ReflectionProperty($router, 'allow');
    $allow->setValue($router, ['POST']);

    // Calling this again must be safe.
    for ($i = 0; $i < 2; $i++) {
      $router->reset();
      $this->assertSame($shared_context, $router->getContext());
      $this->assertSame([], $allow->getValue($router));
    }
  }

}
