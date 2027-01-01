<?php

declare(strict_types=1);

namespace Drupal\worker_isolation_test;

use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Identifies the worker behind a response and injects deliberate faults.
 */
final class IsolationMiddleware implements HttpKernelInterface {

  /**
   * A random identifier, generated once per worker boot.
   */
  private static ?string $boot = NULL;

  /**
   * The number of requests since the worker booted.
   */
  private static int $count = 0;

  /**
   * The container of the previous request.
   */
  private static ?\WeakReference $container = NULL;

  /**
   * The batch that the "batch" fault carries into the next request.
   */
  private static mixed $keptBatch = NULL;

  /**
   * The marker that the "marker" fault carries into the next request.
   */
  private static ?string $keptMarker = NULL;

  public function __construct(private readonly HttpKernelInterface $httpKernel, private readonly ContainerInterface $serviceContainer) {}

  /**
   * {@inheritdoc}
   */
  public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
    self::$boot ??= bin2hex(random_bytes(8));
    self::$count++;
    $same_container = self::$container?->get() === $this->serviceContainer;
    self::$container = \WeakReference::create($this->serviceContainer);

    $fault = $this->serviceContainer->get('state')->get('worker_isolation_test.fault');
    $leaked_marker = $fault === 'marker' ? self::$keptMarker : NULL;
    self::$keptMarker = $request->query->get('marker');
    if ($fault === 'batch' && self::$keptBatch) {
      $batch = &batch_get();
      $batch = self::$keptBatch;
      unset($batch);
    }

    if ($fault === 'late') {
      RequestEnding::runLate();
    }

    $escape = $request->headers->get('X-Isolation-Escape');
    if ($escape === 'before') {
      throw new \Error('Deliberate failure before the HTTP kernel.');
    }
    $response = $this->httpKernel->handle($request, $type, $catch);

    self::$keptBatch = $fault === 'batch' ? batch_get() : NULL;
    // These are thrown outside of the HTTP kernel, which does not catch them.
    match ($escape) {
      NULL => NULL,
      'exception' => throw new \RuntimeException('Deliberate exception outside of the HTTP kernel.'),
      'http' => throw new ServiceUnavailableHttpException(NULL, 'Deliberate HTTP exception.'),
      default => throw new \Error('Deliberate failure outside of the HTTP kernel.'),
    };
    $response->headers->add([
      'X-Isolation-Boot' => self::$boot,
      'X-Isolation-Count' => self::$count,
      'X-Isolation-Same-Container' => (int) $same_container,
      'X-Isolation-Correlation' => $request->headers->get('X-Isolation-Correlation', ''),
      'X-Isolation-Worker' => (int) !empty($_SERVER['FRANKENPHP_WORKER']),
    ]);
    if ($leaked_marker !== NULL) {
      $response->headers->set('X-Isolation-Fault', $leaked_marker);
    }
    return $response;
  }

}
