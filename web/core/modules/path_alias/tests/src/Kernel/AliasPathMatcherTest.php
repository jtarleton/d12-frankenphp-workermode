<?php

declare(strict_types=1);

namespace Drupal\Tests\path_alias\Kernel;

use Drupal\Core\Path\PathMatcher;
use Drupal\KernelTests\KernelTestBase;
use Drupal\path_alias\AliasPathMatcher;
use Drupal\Tests\Traits\Core\PathAliasTestTrait;
use Drupal\TestTools\Attribute\ShareEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests front page detection with and without a path alias.
 */
#[CoversClass(PathMatcher::class)]
#[CoversClass(AliasPathMatcher::class)]
#[Group('path_alias')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment]
class AliasPathMatcherTest extends KernelTestBase {

  use PathAliasTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['path_alias', 'system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUpEnvironment(): void {
    parent::setUpEnvironment();
    $this->installEntitySchema('path_alias');
    $this->installConfig(['system']);
  }

  /**
   * Tests that the same matcher checks the current request each time.
   */
  #[TestWith(['/user/login'])]
  #[TestWith(['/welcome'])]
  public function testIsFrontPageAcrossRequests(string $front_page): void {
    $this->createPathAlias('/user/login', '/welcome');
    $this->config('system.site')->set('page.front', $front_page)->save();

    $matcher = $this->container->get('path.matcher');
    $stack = $this->container->get('request_stack');
    $router = $this->container->get('router.no_access_checks');
    foreach (['/user/login', '/user/password', '/user/login'] as $path) {
      $request = Request::create($path);
      $stack->push($request);
      try {
        $request->attributes->add($router->matchRequest($request));
        $this->assertSame($path === '/user/login', $matcher->isFrontPage());
      }
      finally {
        $stack->pop();
      }
    }
  }

}
