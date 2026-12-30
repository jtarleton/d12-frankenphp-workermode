<?php

declare(strict_types=1);

namespace Drupal\worker_probe;

use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Exposes the state that a request starts with and ends with.
 */
final class ProbeMiddleware implements HttpKernelInterface {

  /**
   * The number of requests that this process has handled.
   */
  private static int $count = 0;

  public function __construct(private readonly HttpKernelInterface $httpKernel, private readonly ContainerInterface $container) {}

  /**
   * {@inheritdoc}
   */
  public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
    $start_uid = $this->container->get('current_user')->id();
    $stale_request = $this->container->get('request_stack')->getMainRequest() !== NULL;
    $state_cached = (bool) $this->container->get('cache.bootstrap')->get('state');
    $lock = $this->container->get('lock');
    $lock_free = $lock->lockMayBeAvailable('worker_probe');
    $batch_clean = !function_exists('batch_get') || !batch_get();
    $response = $this->httpKernel->handle($request, $type, $catch);
    if ($request->headers->has('X-Probe-Lock')) {
      (void) $lock->acquire('worker_probe', 300);
    }
    if ($request->headers->has('X-Probe-Batch')) {
      batch_set(['operations' => [['strlen', ['worker_probe']]]]);
    }
    if ($request->headers->has('X-Probe-Throw')) {
      throw new \Error('Deliberate failure outside of the HTTP kernel.');
    }
    $response->headers->add([
      'X-Probe-Count' => ++self::$count,
      'X-Probe-Start-Uid' => $start_uid,
      'X-Probe-Uid' => $this->container->get('current_user')->id(),
      'X-Probe-Stale-Request' => (int) $stale_request,
      'X-Probe-State-Cached' => (int) $state_cached,
      'X-Probe-Container' => spl_object_id($this->container),
      'X-Probe-Lock-Free' => (int) $lock_free,
      'X-Probe-Batch-Clean' => (int) $batch_clean,
      'X-Probe-Memory' => memory_get_usage(),
    ]);
    return $response;
  }

}
