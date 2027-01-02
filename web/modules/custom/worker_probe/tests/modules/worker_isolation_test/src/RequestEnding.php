<?php

declare(strict_types=1);

namespace Drupal\worker_isolation_test;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Ends requests in different ways and records when their cleanup runs.
 */
final class RequestEnding implements EventSubscriberInterface {

  /**
   * The cleanup that the "late" fault carries into the next request.
   */
  private static ?string $late = NULL;

  /**
   * Registers a shutdown function and ends the request.
   */
  public function end(string $kind, Request $request): Response {
    $marker = $request->query->getAlnum('marker');
    if (\Drupal::state()->get('worker_isolation_test.fault') === 'late') {
      self::$late = $marker;
    }
    else {
      drupal_register_shutdown_function([self::class, 'cleanUp'], $marker);
    }
    switch ($kind) {
      case 'throw':
        throw new \Error('Deliberate failure in a controller.');

      case 'exit':
        exit();

      case 'memory':
        ini_set('memory_limit', (string) (memory_get_usage(TRUE) + 8 * 1024 * 1024));
        $data = str_repeat('x', 64 * 1024 * 1024);
        return new JsonResponse(['size' => strlen($data)]);

      case 'timeout':
        set_time_limit(1);
        // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
        while (TRUE) {
        }

      case 'stream':
        return new StreamedResponse(function (): void {
          print 'partial';
          throw new \Error('Deliberate failure while sending.');
        });

      case 'fragment':
        return new StreamedResponse(function () use ($request): void {
          // BigPipe handles each part of a page as a request of its own.
          \Drupal::requestStack()->push($request->duplicate());
          print 'partial';
          throw new \Error('Deliberate failure while sending a fragment.');
        });

      case 'shutdown':
        drupal_register_shutdown_function([self::class, 'fail']);
        drupal_register_shutdown_function([self::class, 'cleanUp'], $marker . 'second');
        break;

      case 'disconnect':
        usleep(1200000);
        self::record('reached', $marker);
        print str_repeat('x', 100000);
        flush();
        self::record('aborted', $marker, ['aborted' => connection_aborted()]);
        break;
    }
    return new JsonResponse(['ok' => TRUE]);
  }

  /**
   * Fails after the response is sent.
   */
  public function onTerminate(TerminateEvent $event): void {
    if ($event->getRequest()->attributes->get('kind') === 'terminate') {
      throw new \Error('Deliberate failure in kernel.terminate.');
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::TERMINATE => 'onTerminate'];
  }

  /**
   * Shutdown function that fails.
   */
  public static function fail(): void {
    throw new \Error('Deliberate failure in a shutdown function.');
  }

  /**
   * Shutdown function that records the user and the path it runs with.
   */
  public static function cleanUp(string $marker): void {
    self::record('cleanup', $marker, [
      'uid' => (int) \Drupal::currentUser()->id(),
      // Classic mode runs this after the kernel released the request.
      'path' => \Drupal::requestStack()->getCurrentRequest()?->getPathInfo(),
    ]);
  }

  /**
   * Runs the cleanup that the previous request left behind.
   */
  public static function runLate(): void {
    if (self::$late !== NULL) {
      self::cleanUp(self::$late);
      self::$late = NULL;
    }
  }

  /**
   * Stores an event of a request.
   */
  private static function record(string $event, string $marker, array $data = []): void {
    \Drupal::keyValue('worker_isolation_test')->set("$event:$marker", $data);
  }

}
