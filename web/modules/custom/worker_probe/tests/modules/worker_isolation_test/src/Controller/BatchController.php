<?php

declare(strict_types=1);

namespace Drupal\worker_isolation_test\Controller;

use Drupal\worker_isolation_test\BatchCallbacks;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Starts batches and reports the state that a request begins with.
 */
final class BatchController {

  /**
   * Reports the user, the batch and the messages of this request.
   */
  public function observe(): JsonResponse {
    $batch = batch_get();
    $messages = array_map('strval', \Drupal::messenger()->deleteAll()['status'] ?? []);
    return new JsonResponse([
      'uid' => (int) \Drupal::currentUser()->id(),
      'batch' => array_map(fn ($set) => (string) $set['title'], $batch['sets'] ?? []),
      'messages' => $messages,
      'parent' => \Drupal::requestStack()->getParentRequest()?->getRequestUri(),
    ]);
  }

  /**
   * Starts a batch.
   */
  public function start(string $kind, Request $request): Response {
    $marker = $request->query->getAlnum('marker');
    $operations = [];
    $failure = $request->query->getAlpha('failure');
    $sleep = $kind === 'progressive' ? 1010 : 0;
    for ($step = 0; $step < $request->query->getInt('operations', 2); $step++) {
      $operations[] = [[BatchCallbacks::class, 'operation'], [$marker, $step, $failure, $sleep]];
    }
    batch_set([
      'title' => "title $marker",
      'init_message' => "init $marker",
      'operations' => $operations,
      'finished' => [BatchCallbacks::class, 'finished'],
    ]);
    if ($kind === 'progressive') {
      return batch_process();
    }
    if ($kind === 'non-progressive') {
      $batch = &batch_get();
      $batch['progressive'] = FALSE;
      batch_process();
    }
    return new JsonResponse(['ok' => TRUE]);
  }

}
