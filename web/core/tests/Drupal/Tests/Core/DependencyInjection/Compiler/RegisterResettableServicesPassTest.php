<?php

declare(strict_types=1);

namespace Drupal\Tests\Core\DependencyInjection\Compiler;

use Drupal\Component\DependencyInjection\Container;
use Drupal\Component\DependencyInjection\Dumper\OptimizedPhpArrayDumper;
use Drupal\Core\DependencyInjection\Compiler\KeepResetTagsPass;
use Drupal\Core\DependencyInjection\Compiler\RegisterResettableServicesPass;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Tests the collection of services that are reset between requests.
 */
#[CoversClass(RegisterResettableServicesPass::class)]
#[CoversClass(KeepResetTagsPass::class)]
#[Group('DependencyInjection')]
class RegisterResettableServicesPassTest extends UnitTestCase {

  /**
   * Tests the order of services, and the methods of each service.
   */
  public function testMethodsAndOrder(): void {
    $container = $this->createContainer();
    $container->register('untagged', TestResettable::class)->setPublic(TRUE);
    $container->register('last', TestResettable::class)
      ->addTag('kernel.reset', ['method' => 'reset', 'priority' => -10]);
    $container->register('second', TestResettable::class)
      ->addTag('kernel.reset', ['method' => 'reset'])
      ->addTag('kernel.reset', ['method' => 'other', 'on_invalid' => 'ignore']);
    $container->register('third', TestResettable::class)
      ->addTag('kernel.reset', ['method' => 'reset']);
    $container->register('first', TestResettable::class)
      ->addTag('kernel.reset', ['method' => 'reset', 'priority' => 10]);
    $container->compile();

    $this->assertSame([
      'first' => ['reset' => FALSE],
      'second' => ['reset' => FALSE, 'other' => TRUE],
      'third' => ['reset' => FALSE],
      'last' => ['reset' => FALSE],
    ], $container->getParameter('kernel.resettable_services'));
  }

  /**
   * Tests that a priority applies to services that are also autoconfigured.
   */
  public function testAutoconfiguration(): void {
    $container = $this->createContainer();
    $container->registerForAutoconfiguration(ResetInterface::class)
      ->addTag('kernel.reset', ['method' => 'reset']);
    $container->register('explicit', TestResettable::class)
      ->setAutoconfigured(TRUE)
      ->addTag('kernel.reset', ['method' => 'reset', 'priority' => -10]);
    $container->register('autoconfigured', TestResettable::class)
      ->setAutoconfigured(TRUE);
    $container->compile();

    $this->assertSame([
      'autoconfigured' => ['reset' => FALSE],
      'explicit' => ['reset' => FALSE],
    ], $container->getParameter('kernel.resettable_services'));
  }

  /**
   * Tests that a decorated service is reset instead of its decorator.
   */
  public function testDecoratedService(): void {
    $container = $this->createContainer();
    $container->register('service', TestResettable::class)
      ->setPublic(TRUE)
      ->addTag('kernel.reset', ['method' => 'reset'])
      ->addTag('other_tag');
    $container->register('decorator', TestDecorator::class)
      ->setDecoratedService('service')
      ->addArgument(new Reference('decorator.inner'));
    $container->compile();

    $this->assertSame(['decorator.inner' => ['reset' => FALSE]], $container->getParameter('kernel.resettable_services'));
    // Other tags still move to the decorator, which now has the original ID.
    $this->assertSame(['service'], array_keys($container->findTaggedServiceIds('other_tag')));
    $this->assertFalse($container->hasParameter('container.behavior_describing_tags'));

    // The kernel can find the instance that the decorator uses.
    $dumped = new Container((new OptimizedPhpArrayDumper($container))->getArray());
    $this->assertFalse($dumped->initialized('decorator.inner'));
    $decorator = $dumped->get('service');
    $this->assertInstanceOf(TestDecorator::class, $decorator);
    $this->assertTrue($dumped->initialized('decorator.inner'));
    $this->assertSame($decorator->inner, $dumped->get('decorator.inner'));
  }

  /**
   * Tests that the kernel can find the instance of a private service.
   */
  public function testPrivateService(): void {
    $container = $this->createContainer();
    $container->register('private', TestResettable::class)
      ->setPublic(FALSE)
      ->addTag('kernel.reset', ['method' => 'reset']);
    $container->register('public', TestDecorator::class)
      ->setPublic(TRUE)
      ->addArgument(new Reference('private'));
    $container->compile();

    $dumped = new Container((new OptimizedPhpArrayDumper($container))->getArray());
    $this->assertSame($dumped->get('public')->inner, $dumped->get('private'));
  }

  /**
   * Tests that services which are not shared are ignored.
   */
  public function testNotShared(): void {
    $container = $this->createContainer();
    $container->register('service', TestResettable::class)
      ->setShared(FALSE)
      ->addTag('kernel.reset', ['method' => 'reset']);
    $container->compile();
    $this->assertSame([], $container->getParameter('kernel.resettable_services'));
  }

  /**
   * Tests that the method is required.
   */
  public function testMissingMethod(): void {
    $container = $this->createContainer();
    $container->register('service', TestResettable::class)->addTag('kernel.reset');
    $this->expectException(InvalidArgumentException::class);
    $this->expectExceptionMessage('The "kernel.reset" tag of service "service" requires the "method" attribute.');
    $container->compile();
  }

  /**
   * Creates a container with the compiler passes, as registered by core.
   *
   * @see \Drupal\Core\CoreServiceProvider::register()
   */
  protected function createContainer(): ContainerBuilder {
    $container = new ContainerBuilder();
    $container->addCompilerPass(new KeepResetTagsPass());
    $container->addCompilerPass(new RegisterResettableServicesPass(), PassConfig::TYPE_BEFORE_REMOVING);
    return $container;
  }

}

/**
 * A service with a reset method.
 */
class TestResettable implements ResetInterface {

  /**
   * {@inheritdoc}
   */
  public function reset(): void {}

}

/**
 * A service that uses another service, and has no reset method.
 */
class TestDecorator {

  public function __construct(public readonly object $inner) {}

}
