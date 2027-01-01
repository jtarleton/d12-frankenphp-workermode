<?php

declare(strict_types=1);

namespace Drupal\worker_isolation_test;

use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Batch callbacks that record who executed which operation.
 */
final class BatchCallbacks {

  /**
   * Implements callback_batch_operation().
   */
  public static function operation(string $marker, int $step, string $failure, int $sleep, array &$context): void {
    $state = \Drupal::keyValue('worker_isolation_test');
    if ($failure !== '' && $step === 0 && $state->setIfNotExists("failed:$marker", TRUE)) {
      if ($failure === 'exit') {
        exit();
      }
      throw new \RuntimeException("Deliberate failure of $marker");
    }
    // Progressive batches stop after one second: run one operation per request.
    usleep($sleep * 1000);
    $log = $state->get('log', []);
    $log[] = ['marker' => $marker, 'step' => $step, 'uid' => (int) \Drupal::currentUser()->id()];
    $state->set('log', $log);
    $context['results'][] = "$marker:$step";
    $context['message'] = "working on $marker";
  }

  /**
   * Implements callback_batch_finished().
   */
  public static function finished(bool $success, array $results, array $operations): RedirectResponse {
    \Drupal::messenger()->addStatus('finished ' . implode(',', $results));
    return new RedirectResponse(Url::fromRoute('worker_isolation_test.observe')->setAbsolute()->toString());
  }

}
