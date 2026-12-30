<?php

declare(strict_types=1);

namespace Drupal\Tests\Core\DrupalKernel;

use Composer\Autoload\ClassLoader;
use Drupal\Component\DependencyInjection\Container;
use Drupal\Core\DrupalKernel;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

/**
 * Tests that a kernel resets services between the requests that it handles.
 */
#[CoversClass(DrupalKernel::class)]
#[Group('DrupalKernel')]
#[RunTestsInSeparateProcesses]
class DrupalKernelResetServicesTest extends UnitTestCase {

  /**
   * The names of the services that were reset, in order.
   *
   * @var string[]
   */
  protected array $calls = [];

  /**
   * The container of the kernel.
   */
  protected Container $container;

  /**
   * The kernel.
   */
  protected DrupalKernel $kernel;

  /**
   * Handles a request in place of the HTTP kernel.
   */
  protected ?\Closure $handler = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container = new Container([
      'machine_format' => TRUE,
      'parameters' => [
        'kernel.destructable_services' => [],
        'kernel.resettable_services' => [
          'first' => ['reset' => FALSE],
          'unused' => ['reset' => FALSE],
          'optional' => ['doesNotExist' => TRUE, 'reset' => TRUE],
          'last' => ['reset' => FALSE],
        ],
      ],
      'services' => [],
    ]);
    foreach (['first', 'optional', 'last'] as $id) {
      $this->container->set($id, $this->createService($id));
    }
    $this->container->set('request_stack', new RequestStack());
    $this->container->set('http_kernel', new class(fn (Request $request): Response => $this->handler ? ($this->handler)($request) : new Response()) implements HttpKernelInterface, TerminableInterface {

      public function __construct(private readonly \Closure $handler) {}

      /**
       * {@inheritdoc}
       */
      public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
        return ($this->handler)($request);
      }

      /**
       * {@inheritdoc}
       */
      public function terminate(Request $request, Response $response): void {}

    });

    $this->kernel = new DrupalKernel('test', new ClassLoader());
    // Do not let the kernel replace the error handler of PHPUnit.
    $this->setKernelProperty('isEnvironmentInitialized', TRUE);
    $this->setKernelProperty('container', $this->container);
    $this->setKernelProperty('booted', TRUE);
  }

  /**
   * Tests that services are reset before each request after the first.
   */
  public function testResetBetweenRequests(): void {
    $this->handler = function (): Response {
      $this->calls[] = 'handle';
      return new Response();
    };
    $request = new Request();
    $response = $this->kernel->handle($request);
    $this->assertSame(['handle'], $this->calls);
    // A subrequest belongs to the main request that was not terminated yet.
    $this->kernel->handle(new Request(), HttpKernelInterface::SUB_REQUEST);
    $this->assertSame(['handle', 'handle'], $this->calls);
    $this->calls = [];
    // Services are not reset at the end of a request, because other code can
    // still use them.
    $this->kernel->terminate($request, $response);
    $this->assertSame([], $this->calls);

    $this->kernel->handle(new Request());
    $this->assertSame(['first', 'optional', 'last', 'handle'], $this->calls);
    // Resetting must not instantiate services.
    $this->assertFalse($this->container->initialized('unused'));
  }

  /**
   * Tests that nested requests do not reset the state of the outer request.
   */
  public function testNestedRequest(): void {
    $this->handler = function (Request $request): Response {
      if (!$request->attributes->has('nested')) {
        $this->kernel->handle(new Request(attributes: ['nested' => TRUE]));
        $this->kernel->handle(new Request(attributes: ['nested' => TRUE]), HttpKernelInterface::SUB_REQUEST);
      }
      return new Response();
    };
    $this->kernel->handle(new Request());
    $this->assertSame([], $this->calls);
  }

  /**
   * Tests a reset after an exception that prevented termination.
   */
  public function testResetWithoutTermination(): void {
    $request_stack = $this->container->get('request_stack');
    $this->handler = function (Request $request) use ($request_stack): Response {
      // DrupalKernel::preHandle() does this.
      $request_stack->push($request);
      $this->setKernelProperty('prepared', TRUE);
      throw new \Error('Failed request.');
    };
    try {
      $this->kernel->handle(new Request());
      $this->fail('The error was not thrown.');
    }
    catch (\Error $e) {
      $this->assertSame('Failed request.', $e->getMessage());
    }

    $this->handler = function () use ($request_stack): Response {
      $this->assertNull($request_stack->getMainRequest());
      return new Response();
    };
    $this->kernel->handle(new Request());
    $this->assertSame(['first', 'optional', 'last'], $this->calls);
  }

  /**
   * Tests that a request is not handled if a service could not be reset.
   */
  public function testFailingReset(): void {
    $this->kernel->handle(new Request());

    $this->container->set('first', $this->createService('first', new \Error('Failed reset.')));
    $this->handler = fn (): Response => $this->fail('The request must not be handled.');
    // The kernel keeps failing until all services are reset.
    for ($i = 0; $i < 2; $i++) {
      $this->calls = [];
      try {
        $this->kernel->handle(new Request());
        $this->fail('The error was not thrown.');
      }
      catch (\Error $e) {
        $this->assertSame('Failed reset.', $e->getMessage());
      }
      // The other services are reset regardless.
      $this->assertSame(['first', 'optional', 'last'], $this->calls);
    }

    $this->container->set('first', $this->createService('first'));
    $this->handler = NULL;
    $this->assertSame(200, $this->kernel->handle(new Request())->getStatusCode());
  }

  /**
   * Creates a service that records when it is reset.
   */
  protected function createService(string $id, ?\Throwable $exception = NULL): object {
    return new class(function () use ($id, $exception): void {
      $this->calls[] = $id;
      if ($exception) {
        throw $exception;
      }
    }) {

      public function __construct(private readonly \Closure $callback) {}

      /**
       * Resets the service.
       */
      public function reset(): void {
        ($this->callback)();
      }

    };
  }

  /**
   * Sets a protected property of the kernel.
   */
  protected function setKernelProperty(string $name, mixed $value): void {
    (new \ReflectionProperty(DrupalKernel::class, $name))->setValue($this->kernel, $value);
  }

}
