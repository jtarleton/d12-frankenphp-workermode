<?php

declare(strict_types=1);

namespace Drupal\Tests\dynamic_page_cache\Unit;

use Drupal\Core\Cache\CacheableResponse;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Cache\Context\ContextCacheKeys;
use Drupal\Core\Cache\VariationCacheInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\PageCache\RequestPolicyInterface;
use Drupal\Core\PageCache\ResponsePolicyInterface;
use Drupal\dynamic_page_cache\EventSubscriber\DynamicPageCacheSubscriber;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests the dynamic page cache subscriber.
 */
#[CoversClass(DynamicPageCacheSubscriber::class)]
#[Group('dynamic_page_cache')]
class DynamicPageCacheSubscriberTest extends UnitTestCase {

  /**
   * Tests that each request policy result is respected for the response.
   */
  #[TestWith([RequestPolicyInterface::ALLOW, 'MISS'])]
  #[TestWith([NULL, 'MISS'])]
  #[TestWith([RequestPolicyInterface::DENY, 'UNCACHEABLE (request policy)'])]
  public function testRequestPolicyResult(?string $policy_result, string $expected_header): void {
    $subscriber = $this->createSubscriber($policy_result);
    $kernel = $this->createStub(HttpKernelInterface::class);
    $request = new Request();
    $response = new CacheableResponse();

    $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
    $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

    $this->assertSame($expected_header, $response->headers->get(DynamicPageCacheSubscriber::HEADER));
  }

  /**
   * Tests that the subscriber does not keep a request in memory.
   */
  public function testRequestIsReleased(): void {
    $subscriber = $this->createSubscriber(NULL);
    $request = new Request();
    $reference = \WeakReference::create($request);

    $subscriber->onRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
    unset($request);

    $this->assertNull($reference->get());
  }

  /**
   * Creates a subscriber with a fixed request policy result.
   */
  protected function createSubscriber(?string $policy_result): DynamicPageCacheSubscriber {
    // This is not a stub, because PHPUnit test doubles keep their arguments.
    $request_policy = new class($policy_result) implements RequestPolicyInterface {

      public function __construct(private readonly ?string $result) {}

      /**
       * {@inheritdoc}
       */
      public function check(Request $request) {
        return $this->result;
      }

    };
    $cache_contexts_manager = $this->createStub(CacheContextsManager::class);
    $cache_contexts_manager->method('convertTokensToKeys')->willReturn(new ContextCacheKeys([]));
    $cache_contexts_manager->method('optimizeTokens')->willReturn([]);
    $cache_contexts_manager->method('assertValidTokens')->willReturn(TRUE);

    // Merging cache contexts validates them with this service.
    $container = new ContainerBuilder();
    $container->set('cache_contexts_manager', $cache_contexts_manager);
    \Drupal::setContainer($container);

    return new DynamicPageCacheSubscriber(
      $request_policy,
      $this->createStub(ResponsePolicyInterface::class),
      $this->createStub(VariationCacheInterface::class),
      $cache_contexts_manager,
      ['auto_placeholder_conditions' => ['max-age' => 0, 'contexts' => [], 'tags' => []]],
    );
  }

}
