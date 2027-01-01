<?php

declare(strict_types=1);

namespace Drupal\KernelTests\Core\DrupalKernel;

use Drupal\Core\DrupalKernel;
use Drupal\Core\Queue\BatchMemory;
use Drupal\KernelTests\KernelTestBase;
use Drupal\TestTools\Attribute\ShareEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests that a batch does not reach the next main request of the same kernel.
 */
#[CoversClass(DrupalKernel::class)]
#[Group('DrupalKernel')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment(FALSE)]
class DrupalKernelBatchResetTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'batch_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The container of a kernel test is not cached, so the kernel would reboot
    // before each request. Keep the container, as persistent workers do.
    $this->container->get('request_stack')->pop();
    $kernel = $this->getKernel();
    $token = (new \ReflectionMethod(DrupalKernel::class, 'setContainerToken'))->invoke($kernel);
    (new \ReflectionProperty(DrupalKernel::class, 'containerToken'))->setValue($kernel, $token);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    // Shutdown functions of the test process must not update this batch.
    $batch = &batch_get();
    $batch = [];
    parent::tearDown();
  }

  /**
   * Tests that a request cannot continue the batch of the previous request.
   */
  public function testBatchOfPreviousRequest(): void {
    $kernel = $this->getKernel();

    // Start a batch and leave it unfinished.
    $request = Request::create('/batch-test/no-form');
    $response = $kernel->handle($request);
    $this->assertSame(302, $response->getStatusCode());
    $id = batch_get()['id'];
    $kernel->terminate($request, $response);

    // Handle other main requests with the same kernel, as persistent workers
    // do. They must get their batch from the storage, which checks the session,
    // and not the batch that is still in memory.
    $unknown_id = $id + 1000;
    foreach (['start', 'do_nojs', 'do', 'finished'] as $op) {
      $request = Request::create('/batch', 'GET', ['id' => $unknown_id, 'op' => $op]);
      $response = $kernel->handle($request);
      $this->assertSame(404, $response->getStatusCode(), $op);
      $kernel->terminate($request, $response);
    }

    $this->assertSame($this->container, $kernel->getContainer());

    // The batch still exists for the user who started it.
    $batches = $this->container->get('database')->select('batch')->condition('bid', $id)->countQuery()->execute()->fetchField();
    $this->assertSame(1, (int) $batches);
  }

  /**
   * Tests that a batch which was set but not started is dropped.
   */
  public function testUnprocessedBatch(): void {
    $kernel = $this->getKernel();
    $request = Request::create('/batch-test/redirect');
    $kernel->terminate($request, $kernel->handle($request));

    // A request can fail after batch_set() and before batch_process(). The next
    // form submission would then run these operations.
    batch_set(['operations' => [['strlen', ['previous request']]]]);
    $this->assertCount(1, batch_get()['sets']);
    $request = Request::create('/batch-test/redirect');
    $kernel->terminate($request, $kernel->handle($request));
    $this->assertEmpty(batch_get());
  }

  /**
   * Tests that the next batch does not run operations of a failed batch.
   */
  public function testOperationsOfFailedBatch(): void {
    $kernel = $this->getKernel();
    $request = Request::create('/batch-test/redirect');
    $kernel->terminate($request, $kernel->handle($request));

    // Non-progressive batches keep their operations in memory.
    $this->setNonProgressiveBatch('old');
    $kernel->terminate($request, $kernel->handle($request));
    $batch = $this->setNonProgressiveBatch('new');
    $queue = _batch_queue($batch['sets'][0]);
    $this->assertInstanceOf(BatchMemory::class, $queue);
    $this->assertSame([['strlen', ['new']]], $queue->getAllItems());
  }

  /**
   * Sets a batch that does not use the database, without running it.
   *
   * @param string $value
   *   The argument of the batch operation.
   *
   * @return array
   *   The batch.
   */
  private function setNonProgressiveBatch(string $value): array {
    batch_set(['operations' => [['strlen', [$value]]]]);
    $batch = &batch_get();
    $batch['progressive'] = FALSE;
    $batch['id'] = 'non-progressive';
    _batch_populate_queue($batch, '0');
    return $batch;
  }

  /**
   * Gets the kernel of this test.
   *
   * @return \Drupal\Core\DrupalKernel
   *   The kernel.
   */
  private function getKernel(): DrupalKernel {
    $kernel = $this->container->get('kernel');
    $this->assertInstanceOf(DrupalKernel::class, $kernel);
    return $kernel;
  }

  /**
   * {@inheritdoc}
   */
  public function checkErrorHandlerOnTearDown(): void {
    // This test calls DrupalKernel::handle(), which sets Drupal's error
    // handler in DrupalKernel::bootEnvironment(). That invalidates this check.
  }

}
