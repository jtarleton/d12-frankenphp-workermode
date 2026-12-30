<?php

declare(strict_types=1);

namespace Drupal\Tests\Core\EventDispatcher;

use Drupal\Core\DependencyInjection\Compiler\RegisterEventSubscribersPass;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\EventDispatcher\EventDispatcher;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\EventDispatcher\DependencyInjection\RegisterListenersPass;
use Symfony\Component\EventDispatcher\EventDispatcher as SymfonyEventDispatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Tests the removal of listeners added at runtime.
 */
#[CoversClass(EventDispatcher::class)]
#[CoversClass(RegisterEventSubscribersPass::class)]
#[Group('EventDispatcher')]
class EventDispatcherTest extends UnitTestCase {

  /**
   * Tests that reset() removes only listeners added after locking.
   */
  public function testReset(): void {
    $dispatcher = new EventDispatcher();
    $registered = static function (): void {};
    $dispatcher->addListener('test', $registered);
    $dispatcher->lockRegistrations();

    $dispatcher->addListener('test', static function (): void {});
    $dispatcher->addSubscriber(new TestRuntimeSubscriber());
    $this->assertCount(3, $dispatcher->getListeners('test'));
    $this->assertTrue($dispatcher->hasListeners('other'));

    $dispatcher->reset();
    $this->assertSame([$registered], $dispatcher->getListeners('test'));
    $this->assertFalse($dispatcher->hasListeners('other'));

    // A listener removed before the reset does not cause an error.
    $runtime = static function (): void {};
    $dispatcher->addListener('test', $runtime);
    $dispatcher->removeListener('test', $runtime);
    $dispatcher->reset();
    $this->assertSame([$registered], $dispatcher->getListeners('test'));
  }

  /**
   * Tests that the compiler pass locks registrations after subscribers.
   */
  public function testCompilerPass(): void {
    $container = new ContainerBuilder();
    $container->register('event_dispatcher', EventDispatcher::class);
    $container->register('subscriber', TestRuntimeSubscriber::class)
      ->addTag('event_subscriber');
    (new RegisterEventSubscribersPass(new RegisterListenersPass()))->process($container);
    $calls = $container->getDefinition('event_dispatcher')->getMethodCalls();
    $this->assertSame('addListener', $calls[0][0]);
    $this->assertSame(['lockRegistrations', []], end($calls));

    // Other dispatcher classes are left unchanged.
    $container = new ContainerBuilder();
    $container->register('event_dispatcher', SymfonyEventDispatcher::class);
    (new RegisterEventSubscribersPass(new RegisterListenersPass()))->process($container);
    $this->assertSame([], $container->getDefinition('event_dispatcher')->getMethodCalls());
  }

}

/**
 * Subscribes to two test events.
 */
class TestRuntimeSubscriber implements EventSubscriberInterface {

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return ['test' => 'onEvent', 'other' => 'onEvent'];
  }

  /**
   * Handles an event.
   */
  public function onEvent(): void {}

}
