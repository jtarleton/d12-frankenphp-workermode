<?php

declare(strict_types=1);

namespace Drupal\KernelTests\Core\DrupalKernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DrupalKernel;
use Drupal\Core\Session\UserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\TestTools\Attribute\ShareEnvironment;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests that core services are reset between requests handled by one kernel.
 */
#[Group('DrupalKernel')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment(FALSE)]
class ServiceResetTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'path_alias'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Do not let the kernel replace the error handler of PHPUnit.
    (new \ReflectionProperty(DrupalKernel::class, 'isEnvironmentInitialized'))->setValue(NULL, TRUE);
    $this->installEntitySchema('path_alias');
  }

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // Kernel tests use memory backends, which do not keep items when reset.
    $container->getDefinition('cache.bootstrap')
      ->setFactory([new Reference('cache.backend.database'), 'get']);
  }

  /**
   * Tests that the state of one request does not reach the next one.
   */
  public function testReset(): void {
    $this->installConfig(['system']);
    $kernel = $this->container->get('kernel');
    $this->assertInstanceOf(DrupalKernel::class, $kernel);
    $handle = function () use ($kernel): void {
      $request = Request::create('/user/login');
      $kernel->terminate($request, $kernel->handle($request));
    };
    $handle();

    $current_user = $this->container->get('current_user');
    $current_user->setAccount(new UserSession(['uid' => 2]));

    $theme_manager = $this->container->get('theme.manager');
    $theme_manager->getActiveTheme();
    $active_theme = new \ReflectionProperty($theme_manager, 'activeTheme');
    $this->assertNotNull($active_theme->getValue($theme_manager));

    $state = $this->container->get('state');
    $state->set('reset_test', 'old');
    $this->container->get('cache.memory')->set('reset_test', 'old');
    $this->assertTrue($this->container->get('lock')->acquire('reset_test'));
    $config_factory = $this->container->get('config.factory');
    $this->assertSame('', $config_factory->get('system.site')->get('name'));

    // Change state and configuration like another process does, without the
    // services that this kernel uses.
    $this->container->get('keyvalue')->get('state')->set('reset_test', 'new');
    $this->container->get('cache.bootstrap')->delete('state');
    $data = $this->container->get('config.storage')->read('system.site');
    $this->container->get('config.storage')->write('system.site', ['name' => 'New'] + $data);
    $this->assertSame('old', $state->get('reset_test'));
    $this->assertSame('', $config_factory->get('system.site')->get('name'));

    $container = $this->container;
    $handle();

    // The services are the same instances, without the old data.
    $this->assertSame($container, $kernel->getContainer());
    $this->assertSame($current_user, $container->get('current_user'));
    $this->assertTrue($current_user->isAnonymous());
    $this->assertSame($state, $container->get('state'));
    $this->assertSame('new', $state->get('reset_test'));
    $this->assertSame('New', $config_factory->get('system.site')->get('name'));
    $this->assertFalse($container->get('cache.memory')->get('reset_test'));
    $this->assertTrue($container->get('lock')->lockMayBeAvailable('reset_test'));
  }

  /**
   * Tests that resetting services does not delete shared cache items.
   */
  public function testSharedCache(): void {
    $kernel = $this->container->get('kernel');
    $this->assertInstanceOf(DrupalKernel::class, $kernel);
    $kernel->handle(Request::create('/user/login'));
    $this->container->get('state');
    $cache = $this->container->get('cache.bootstrap');
    $cache->set('state', ['reset_test' => 'cached']);
    $checksum = $this->container->get('cache_tags.invalidator.checksum');
    $before = $checksum->getCurrentChecksum(['routes', 'config:system.site']);

    (new \ReflectionMethod($kernel, 'resetServices'))->invoke($kernel);

    $this->assertSame(['reset_test' => 'cached'], $this->container->get('cache.bootstrap')->get('state')->data ?? NULL);
    $this->assertSame($before, $checksum->getCurrentChecksum(['routes', 'config:system.site']));
  }

  /**
   * Tests that all registered reset methods exist and can be called.
   */
  public function testRegisteredMethods(): void {
    $services = $this->container->getParameter('kernel.resettable_services');
    // Services that other services depend on when they are reset go first.
    $this->assertSame('cache_tags.invalidator.checksum', array_key_first($services));
    $this->assertSame('current_user', array_key_last($services));
    foreach ($services as $id => $methods) {
      $service = $this->container->get($id);
      foreach ($methods as $method => $optional) {
        if (!$optional || method_exists($service, $method)) {
          $this->assertSame(0, (new \ReflectionMethod($service, $method))->getNumberOfRequiredParameters(), "$id::$method()");
        }
      }
    }
  }

}
