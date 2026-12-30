<?php

declare(strict_types=1);

namespace Drupal\Tests\Core\DrupalKernel;

use Symfony\Component\DependencyInjection\ContainerBuilder as SymfonyContainerBuilder;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpFoundation\RequestStack;
use Composer\Autoload\ClassLoader;
use Drupal\Core\DrupalKernel;
use Drupal\Tests\UnitTestCase;
use org\bovigo\vfs\vfsStream;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests Drupal\Core\DrupalKernel.
 */
#[CoversClass(DrupalKernel::class)]
#[Group('DrupalKernel')]
class DrupalKernelTest extends UnitTestCase {

  /**
   * Tests that repeated namespace registration does not add duplicate paths.
   */
  public function testRepeatedNamespaceRegistration(): void {
    $loader = new ClassLoader();
    $loader->addPsr4('Drupal\\example\\', '/external');
    $kernel = new DrupalKernel('test', $loader, TRUE, '/drupal');
    $register = new \ReflectionMethod(DrupalKernel::class, 'classLoaderAddMultiplePsr4');
    $namespaces = [
      // Put example_z before example to verify that removing duplicates
      // preserves the original lookup order.
      'Drupal\\example' => ['modules/example_z/src', 'modules/example/src', 'modules/example_z/src'],
      'Drupal\\other' => 'modules/other/src',
    ];
    // Simulate repeated kernel boots by registering the same namespaces
    // multiple times.
    for ($i = 0; $i < 10; $i++) {
      $register->invoke($kernel, $namespaces);
    }
    $this->assertSame([
      'Drupal\\example\\' => ['/external', '/drupal/modules/example_z/src', '/drupal/modules/example/src'],
      'Drupal\\other\\' => ['/drupal/modules/other/src'],
    ], $loader->getPrefixesPsr4());

    // Another boot may discover a new path for an existing namespace.
    $register->invoke($kernel, ['Drupal\\example' => ['modules/example/src', 'modules/new/src']]);
    $this->assertSame([
      '/external',
      '/drupal/modules/example_z/src',
      '/drupal/modules/example/src',
      '/drupal/modules/new/src',
    ], $loader->getPrefixesPsr4()['Drupal\\example\\']);

    // Verify that registering namespaces on a second class loader also
    // preserves existing paths and avoids duplicates.
    $other_loader = new ClassLoader();
    $other_loader->addPsr4('Drupal\\example\\', '/other-external');
    $register->invoke($kernel, $namespaces, $other_loader);
    $register->invoke($kernel, $namespaces, $other_loader);
    $this->assertSame([
      '/other-external',
      '/drupal/modules/example_z/src',
      '/drupal/modules/example/src',
    ], $other_loader->getPrefixesPsr4()['Drupal\\example\\']);
  }

  /**
   * Tests hostname validation with settings.
   *
   * @see ::setupTrustedHosts
   */
  #[DataProvider('providerTestTrustedHosts')]
  public function testTrustedHosts($host, $server_name, string $message, $expected = FALSE): void {
    $request = new Request();

    $trusted_host_patterns = [
      '^example\.com$',
      '^.+\.example\.com$',
      '^example\.org',
      '^.+\.example\.org',
    ];

    if (!empty($host)) {
      $request->headers->set('HOST', $host);
    }

    $request->server->set('SERVER_NAME', $server_name);

    $method = new \ReflectionMethod('Drupal\Core\DrupalKernel', 'setupTrustedHosts');
    $valid_host = $method->invoke(NULL, $request, $trusted_host_patterns);

    $this->assertSame($expected, $valid_host, $message);

    // Reset the trusted hosts because it is statically stored on the request.
    $method->invoke(NULL, $request, []);
    // Reset the request factory because it is statically stored on the request.
    Request::setFactory(NULL);
  }

  /**
   * Provides test data for testTrustedHosts().
   */
  public static function providerTestTrustedHosts(): array {
    $data = [];

    // Tests canonical URL.
    $data[] = [
      'www.example.com',
      'www.example.com',
      'canonical URL is trusted',
      TRUE,
    ];

    // Tests missing hostname for HTTP/1.0 compatibility where the Host
    // header is optional.
    $data[] = [NULL, 'www.example.com', 'empty Host is valid', TRUE];

    // Tests the additional patterns from the settings.
    $data[] = [
      'example.com',
      'www.example.com',
      'host from settings is trusted',
      TRUE,
    ];
    $data[] = [
      'subdomain.example.com',
      'www.example.com',
      'host from settings is trusted',
      TRUE,
    ];
    $data[] = [
      'www.example.org',
      'www.example.com',
      'host from settings is trusted',
      TRUE,
    ];
    $data[] = [
      'example.org',
      'www.example.com',
      'host from settings is trusted',
      TRUE,
    ];

    // Tests mismatch.
    $data[] = [
      'www.black_hat.com',
      'www.example.com',
      'unspecified host is untrusted',
      FALSE,
    ];

    return $data;
  }

  /**
   * Tests shutdown retains context and runs even when termination throws.
   */
  #[RunInSeparateProcess]
  public function testWorkerTerminationException(): void {
    require_once DRUPAL_ROOT . '/core/includes/bootstrap.inc';
    $_SERVER['APP_RUNTIME_MODE'] = 'web=1&worker=1';
    $request = new Request();
    $stack = new RequestStack();
    $stack->push($request);
    $http_kernel = $this->createMock(HttpKernel::class);
    $exception = new \RuntimeException('Termination failed.');
    $http_kernel->expects($this->once())->method('terminate')->willThrowException($exception);
    $container = new SymfonyContainerBuilder();
    $container->set('http_kernel', $http_kernel);
    $container->set('request_stack', $stack);
    $container->setParameter('kernel.destructable_services', []);
    $kernel = new DrupalKernel('test', new ClassLoader());
    foreach (['container' => $container, 'booted' => TRUE, 'prepared' => TRUE] as $property => $value) {
      (new \ReflectionProperty($kernel, $property))->setValue($kernel, $value);
    }
    $called = FALSE;
    drupal_register_shutdown_function(function () use (&$called, $stack, $request): void {
      $this->assertSame($request, $stack->getCurrentRequest());
      $called = TRUE;
    });
    try {
      $kernel->terminate($request, new Response());
      $this->fail('The termination exception must propagate.');
    }
    catch (\RuntimeException $actual) {
      $this->assertSame($exception, $actual);
    }
    $this->assertTrue($called);
    $this->assertNull($stack->getCurrentRequest());
    $this->assertEmpty(drupal_register_shutdown_function());
    unset($_SERVER['APP_RUNTIME_MODE']);
  }

  /**
   * Tests site path finding.
   *
   * This test is run in a separate process since it defines DRUPAL_ROOT. This
   * stops any possible pollution of other tests.
   */
  #[RunInSeparateProcess]
  public function testFindSitePath(): void {
    $vfs_root = vfsStream::setup('drupal_root');
    $sites_php = <<<'EOD'
<?php
$sites['8888.www.example.org'] = 'example';
EOD;

    // Create the expected directory structure.
    vfsStream::create([
      'sites' => [
        'sites.php' => $sites_php,
        'example' => [
          'settings.php' => 'test',
        ],
      ],
    ]);

    $request = new Request();
    $request->server->set('SERVER_NAME', 'www.example.org');
    $request->server->set('SERVER_PORT', '8888');
    $request->server->set('SCRIPT_NAME', '/index.php');
    $this->assertEquals('sites/example', DrupalKernel::findSitePath($request, TRUE, $vfs_root->url()));
    $this->assertEquals('sites/example', DrupalKernel::findSitePath($request, FALSE, $vfs_root->url()));
  }

  /**
   * Tests un booted terminate.
   *
   * @see ::terminate
   */
  #[RunInSeparateProcess]
  public function testUnBootedTerminate(): void {
    $kernel = new DrupalKernel('test', new ClassLoader());
    $kernel->terminate(new Request(), new Response());
    $this->assertTrue(TRUE, "\Drupal\Core\DrupalKernel::terminate() called without error on kernel which has not booted");
  }

  /**
   * Tests resetting services between persistent requests.
   */
  public function testResetForNextRequest(): void {
    $services = [];
    foreach (['required', 'optional', 'missing', 'closure', 'throws', 'after_throw', 'unused'] as $id) {
      $services[$id] = new TestResettableService();
    }
    $container = $this->createStub(ContainerInterface::class);
    $container->method('initialized')->willReturnCallback(static fn(string $id): bool => $id !== 'unused');
    $container->method('get')->willReturnCallback(static fn(string $id): object => $services[$id]);
    $services['throws']->exception = new \RuntimeException('Reset failed.');

    $kernel = new TestResetKernel('test', new ClassLoader());
    $kernel->resetContainer = $container;
    $kernel->services = [
      'required' => 'reset',
      'optional' => '?reset',
      'missing' => '?doesNotExist',
      'closure' => static fn(TestResettableService $service) => $service->reset('closure'),
      'throws' => 'reset',
      'after_throw' => 'reset',
      'unused' => 'reset',
    ];
    try {
      $kernel->resetServices();
      $this->fail('The exception of a failing reset was not rethrown.');
    }
    catch (\RuntimeException $e) {
      $this->assertSame('Reset failed.', $e->getMessage());
    }

    $this->assertSame(['reset'], $services['required']->calls);
    $this->assertSame(['reset'], $services['optional']->calls);
    $this->assertSame([], $services['missing']->calls);
    $this->assertSame(['closure'], $services['closure']->calls);
    // A failing reset does not prevent later resets.
    $this->assertSame(['reset'], $services['after_throw']->calls);
    // Services that were not instantiated are not reset.
    $this->assertSame([], $services['unused']->calls);
  }

  /**
   * Tests resetting protected properties of a service without reset method.
   */
  public function testResetProperties(): void {
    $service = new TestResettableService();
    $service->reset();
    $reset = TestResetKernel::resetPropertiesFor(['state' => [], 'undeclared' => TRUE]);
    $reset($service);
    $this->assertSame([], $service->getState());
    $this->assertFalse(property_exists($service, 'undeclared'));
  }

}

/**
 * Exposes the reset of services between requests with a configurable list.
 */
class TestResetKernel extends DrupalKernel {

  /**
   * The services to reset.
   *
   * @var array<string, string|\Closure>
   */
  public array $services = [];

  /**
   * {@inheritdoc}
   */
  protected function getRequestResetServices(): array {
    return $this->services;
  }

  /**
   * The container with the services to reset.
   */
  public ContainerInterface $resetContainer;

  /**
   * Returns a reset that sets properties of a service.
   */
  public static function resetPropertiesFor(array $values): \Closure {
    return static::resetProperties($values);
  }

  /**
   * Resets the services for the next request.
   */
  public function resetServices(): void {
    $this->container = $this->resetContainer;
    $this->resetForNextRequest();
  }

}

/**
 * Records calls to its reset method.
 */
class TestResettableService {

  /**
   * The arguments of each reset call.
   *
   * @var string[]
   */
  public array $calls = [];

  /**
   * An exception to throw on reset.
   */
  public ?\Throwable $exception = NULL;

  /**
   * Protected state, changed by each reset.
   */
  protected array $state = [];

  /**
   * Gets the protected state.
   */
  public function getState(): array {
    return $this->state;
  }

  /**
   * Records a reset.
   */
  public function reset(string $source = 'reset'): void {
    $this->calls[] = $source;
    $this->state[] = $source;
    if ($this->exception) {
      throw $this->exception;
    }
  }

}

/**
 * A fake autoloader for testing.
 */
class FakeAutoloader {

  /**
   * Registers this instance as an autoloader.
   *
   * @param bool $prepend
   *   Whether to prepend the autoloader or not.
   */
  public function register($prepend = FALSE): void {
    spl_autoload_register([$this, 'loadClass'], TRUE, $prepend);
  }

  /**
   * Deregisters this instance as an autoloader.
   */
  public function unregister(): void {
    spl_autoload_unregister([$this, 'loadClass']);
  }

  /**
   * Loads the given class or interface.
   *
   * This class never loads.
   */
  public function loadClass(): NULL {
    return NULL;
  }

  /**
   * Finds a file by class name while caching lookups to APC.
   *
   * This class never finds.
   */
  public function findFile(): NULL {
    return NULL;
  }

}
