<?php

declare(strict_types=1);

namespace Drupal\KernelTests\Core\Bootstrap;

use Drupal\Core\Batch\BatchStorageInterface;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\KernelTests\KernelTestBase;
use Drupal\TestTools\Attribute\ShareEnvironment;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests.
 */
#[Group('Bootstrap')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment]
class ShutdownFunctionTest extends KernelTestBase {

  /**
   * Flag to indicate if ::shutdownOne() called.
   *
   * @var bool
   */
  protected $shutDownOneCalled = FALSE;

  /**
   * Flag to indicate if ::shutdownTwo() called.
   *
   * @var bool
   */
  protected $shutDownTwoCalled = FALSE;

  /**
   * Tests that shutdown functions can be added by other shutdown functions.
   */
  public function testShutdownFunctionInShutdownFunction(): void {
    // Ensure there are no shutdown functions registered before starting the
    // test.
    $this->assertEmpty(drupal_register_shutdown_function());
    // Register a shutdown function that, when called, will register another
    // shutdown function.
    drupal_register_shutdown_function([$this, 'shutdownOne']);
    $this->assertCount(1, drupal_register_shutdown_function());

    // Simulate the Drupal shutdown.
    _drupal_shutdown_function();

    // Test that the expected functions are called.
    $this->assertTrue($this->shutDownOneCalled);
    $this->assertTrue($this->shutDownTwoCalled);
    $this->assertCount(2, drupal_register_shutdown_function());
  }

  /**
   * Tests request cleanup consumes nested callbacks without replaying them.
   */
  public function testRequestShutdown(): void {
    $events = [];
    $owner = new \stdClass();
    $reference = \WeakReference::create($owner);
    drupal_register_shutdown_function(static function () use (&$events, $owner): void {
      $owner->called = TRUE;
      $events[] = 'first';
      drupal_register_shutdown_function(static function () use (&$events): void {
        $events[] = 'nested';
      });
      _drupal_shutdown_request();
    });
    drupal_register_shutdown_function(static function () use (&$events): void {
      $events[] = 'second';
    });
    unset($owner);
    _drupal_shutdown_request();
    $this->assertSame(['first', 'second', 'nested'], $events);
    $this->assertNull($reference->get());
    $this->assertEmpty(drupal_register_shutdown_function());
    _drupal_shutdown_request();
    _drupal_shutdown_function();
    $this->assertCount(3, $events);
    drupal_register_shutdown_function(static function () use (&$events): void {
      $events[] = 'next request';
    });
    _drupal_shutdown_request();
    $this->assertSame('next request', end($events));
    $this->assertEmpty(drupal_register_shutdown_function());
  }

  /**
   * Tests a failed callback does not prevent remaining request cleanup.
   */
  public function testFailedRequestCallback(): void {
    $this->container->get('config.storage')->write('system.logging', ['error_level' => 'hide']);
    $log = ini_set('error_log', '/dev/null');
    try {
      drupal_register_shutdown_function(static function (): void {
        throw new \RuntimeException('Expected shutdown failure.');
      });
      drupal_register_shutdown_function([$this, 'shutdownTwo']);
      _drupal_shutdown_request();
      $this->assertTrue($this->shutDownTwoCalled);
      $this->assertEmpty(drupal_register_shutdown_function());
    }
    finally {
      ini_set('error_log', $log);
    }
  }

  /**
   * Tests request cleanup persists batch progress and releases database locks.
   */
  public function testBatchAndLockCleanup(): void {
    require_once $this->root . '/core/includes/form.inc';
    require_once $this->root . '/core/includes/batch.inc';
    $batch = &batch_get();
    $batch = ['id' => 123, 'sets' => []];
    _batch_needs_update(TRUE);
    $storage = $this->createMock(BatchStorageInterface::class);
    $storage->expects($this->once())->method('update')->with($batch);
    $this->container->set('batch.storage', $storage);
    drupal_register_shutdown_function('_batch_shutdown');
    $lock = new DatabaseLockBackend($this->container->get('database'));
    $this->assertTrue($lock->acquire('request_shutdown'));
    $this->assertFalse($lock->lockMayBeAvailable('request_shutdown'));
    _drupal_shutdown_request();
    $this->assertTrue($lock->lockMayBeAvailable('request_shutdown'));
    $this->assertEmpty(drupal_register_shutdown_function());
    _drupal_shutdown_request();
    $batch = [];
    _batch_needs_update(FALSE);
  }

  /**
   * Tests database commit callbacks register again after request shutdown.
   */
  #[\PHPUnit\Framework\Attributes\IgnoreDeprecations]
  public function testTransactionCleanupAcrossRequests(): void {
    for ($i = 0; $i < 2; $i++) {
      $transaction = $this->container->get('database')->startTransaction();
      $callbacks = drupal_register_shutdown_function();
      $this->assertContains('\\Drupal\\Core\\Database\\Database::commitAllOnShutdown', array_column($callbacks, 'callback'));
      _drupal_shutdown_request();
      $this->assertEmpty(drupal_register_shutdown_function());
      $this->assertFalse($this->container->get('database')->inTransaction());
      unset($transaction);
    }
  }

  /**
   * Tests shutdown functions by registering another shutdown function.
   */
  public function shutdownOne(): void {
    drupal_register_shutdown_function([$this, 'shutdownTwo']);
    $this->shutDownOneCalled = TRUE;
  }

  /**
   * Tests shutdown functions by being registered during shutdown.
   */
  public function shutdownTwo(): void {
    $this->shutDownTwoCalled = TRUE;
  }

}
