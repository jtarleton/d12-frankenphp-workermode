<?php

declare(strict_types=1);

namespace Drupal\Tests\worker_probe\Functional;

use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;

/**
 * Tests that a batch stays with the visitor who started it.
 */
#[Group('worker_probe')]
#[RunTestsInSeparateProcesses]
class BatchIsolationTest extends WorkerIsolationTestBase {

  /**
   * Differences from the behavior of classic mode.
   */
  private array $violations = [];

  /**
   * Visitor A, who is logged in.
   */
  private Client $a;

  /**
   * The user ID of visitor A.
   */
  private int $uid;

  /**
   * Tests all ways in which the request of visitor A can end.
   */
  public function testBatchIsolation(): void {
    $this->prepare();
    $only = getenv('WORKER_ISOLATION_SCENARIO');
    $scenarios = [
      'started',
      'progress',
      'exception',
      'escape',
      'exit',
      'completed',
      'second',
      'unprocessed',
      'nonprogressive',
    ];
    foreach ($scenarios as $scenario) {
      if (!$only || $only === $scenario) {
        $this->startServer();
        $this->$scenario("A$scenario", "B$scenario");
      }
    }
    $this->assertSame([], $this->violations);
  }

  /**
   * Tests that the checks above detect a batch that is carried over.
   */
  public function testBatchControl(): void {
    $this->prepare();
    $this->container->get('state')->set('worker_isolation_test.fault', 'batch');
    $this->started('Acontrol', 'Bcontrol');
    if (self::isWorker()) {
      $this->assertContains('Acontrol: B observes a batch', $this->violations);
      $this->assertContains('Acontrol: marker of A in the response to B for an unknown batch', $this->violations);
    }
    else {
      $this->assertSame([], $this->violations);
    }
  }

  /**
   * Tests that the harness detects a marker that is carried over.
   */
  public function testMarkerControl(): void {
    $this->prepare();
    $b = $this->visitor();
    foreach (['' => '', 'marker' => 'Amarker', 'removed' => ''] as $fault => $expected) {
      $this->container->get('state')->set('worker_isolation_test.fault', $fault);
      $this->send($this->a, 'A', '/worker-isolation/observe?marker=Amarker');
      $response = $this->send($b, 'B', '/worker-isolation/observe');
      $this->assertSame(self::isWorker() ? $expected : '', $response->getHeaderLine('X-Isolation-Fault'));
      $this->assertSame(0, $this->json($response)['uid']);
    }
    // The application and the container persist in a worker.
    $response = $this->send($b, 'B', '/worker-isolation/observe');
    $this->assertSame((string) (int) self::isWorker(), $response->getHeaderLine('X-Isolation-Same-Container'));
  }

  /**
   * A started a batch and has not processed anything.
   */
  private function started(string $a, string $b): void {
    $id = $this->start($this->a, 'A', $a);
    $this->probe($a, $b, $id);
    $this->resume($this->a, 'A', $a, $id, $this->uid);
  }

  /**
   * A processed one of two operations.
   */
  private function progress(string $a, string $b): void {
    $id = $this->start($this->a, 'A', $a);
    $this->step($this->a, 'A', $id);
    $this->probe($a, $b, $id);
    $this->resume($this->a, 'A', $a, $id, $this->uid);
  }

  /**
   * An operation of A throws an exception.
   */
  private function exception(string $a, string $b): void {
    $id = $this->start($this->a, 'A', $a, '&failure=exception');
    $this->check("$a: A gets an error", $this->step($this->a, 'A', $id)->getStatusCode() === 500);
    $this->probe($a, $b, $id);
    $this->resume($this->a, 'A', $a, $id, $this->uid);
  }

  /**
   * An error escapes the HTTP kernel, so that the worker is replaced.
   */
  private function escape(string $a, string $b): void {
    $id = $this->start($this->a, 'A', $a);
    $this->send($this->a, 'A', "/batch?id=$id&op=do&_format=json", ['headers' => ['X-Isolation-Escape' => '1']], 'POST');
    $this->send($this->visitor(), 'B', '/worker-isolation/observe', replaced: TRUE);
    $this->probe($a, $b, $id);
    $this->resume($this->a, 'A', $a, $id, $this->uid);
  }

  /**
   * An operation of A ends the process.
   */
  private function exit(string $a, string $b): void {
    $id = $this->start($this->a, 'A', $a, '&failure=exit');
    $boot = $this->lastWorker['boot'];
    $this->step($this->a, 'A', $id);
    $response = $this->send($this->visitor(), 'B', '/worker-isolation/observe', replaced: TRUE);
    $this->check("$a: the worker is replaced", $response->getHeaderLine('X-Isolation-Boot') !== $boot);
    $this->probe($a, $b, $id);
    $this->resume($this->a, 'A', $a, $id, $this->uid);
  }

  /**
   * A completed the batch.
   */
  private function completed(string $a, string $b): void {
    $id = $this->start($this->a, 'A', $a);
    $this->resume($this->a, 'A', $a, $id, $this->uid);
    $this->probe($a, $b, $id);
  }

  /**
   * A starts a second batch while the first one is not complete.
   */
  private function second(string $a, string $b): void {
    $first = $this->start($this->a, 'A', $a);
    $second = $this->start($this->a, 'A', $a . '2');
    $this->check("$a: two batches have two IDs", $first !== $second);
    $this->probe($a, $b, $first);
    $this->resume($this->a, 'A', $a, $first, $this->uid);
    $this->resume($this->a, 'A', $a . '2', $second, $this->uid);
  }

  /**
   * A defines a batch without processing it, then B submits another form.
   */
  private function unprocessed(string $a, string $b): void {
    $this->send($this->a, 'A', "/worker-isolation/batch/unprocessed?marker=$a");
    $visitor = $this->visitor();
    $values = ['form_id' => 'worker_isolation_test_plain_form', 'op' => 'Save'];
    $response = $this->send($visitor, 'B', '/worker-isolation/form', ['form_params' => $values], 'POST');
    $this->check("$a: the form of B is not redirected to a batch", str_ends_with($response->getHeaderLine('Location'), '/worker-isolation/observe'));
    $this->check("$a: B gets the message of the form", $this->json($this->send($visitor, 'B', '/worker-isolation/observe'))['messages'] === ['plain form saved']);
  }

  /**
   * A non-progressive batch of A fails, then B runs one.
   */
  private function nonprogressive(string $a, string $b): void {
    $this->send($this->a, 'A', "/worker-isolation/batch/non-progressive?marker=$a&failure=exception");
    $this->send($this->visitor(), 'B', "/worker-isolation/batch/non-progressive?marker=$b");
    $this->check("$a: B does not execute operations of A", $this->log($a) === []);
    $this->check("$a: B executes its own operations", $this->log($b) === [[0, 0], [1, 0]]);
  }

  /**
   * Checks everything that visitor B can see or do after a request of A.
   */
  private function probe(string $a, string $b, string $id): void {
    $visitor = $this->visitor();
    $before = $this->log($a);
    $observed = $this->json($this->send($visitor, 'B', '/worker-isolation/observe'));
    $this->check("$a: B observes a batch", $observed['batch'] === []);
    $this->check("$a: B is not anonymous", $observed['uid'] === 0);
    $this->check("$a: B gets messages", $observed['messages'] === []);

    $response = $this->send($visitor, 'B', '/batch?id=999999&op=start');
    $this->check("$a: B can open an unknown batch", $response->getStatusCode() === 404);
    $this->check("$a: marker of A in the response to B for an unknown batch", !str_contains((string) $response->getBody(), $a));

    $response = $this->step($visitor, 'B', $id);
    $this->check("$a: B can process the batch of A", $response->getStatusCode() === 404);
    $this->check("$a: marker of A in the response to B for the batch of A", !str_contains((string) $response->getBody(), $a));
    $this->check("$a: B executed operations of A", $this->log($a) === $before);

    $own = $this->start($visitor, 'B', $b, '&operations=1');
    $this->check("$a: B gets the batch ID of A", $own !== $id);
    $this->resume($visitor, 'B', $b, $own, 0, 1);
  }

  /**
   * Completes a batch and checks its operations and its message.
   */
  private function resume(Client $visitor, string $who, string $marker, string $id, int $uid, int $operations = 2): void {
    $done = FALSE;
    for ($i = 0; $i < $operations + 2 && !$done; $i++) {
      $response = $this->step($visitor, $who, $id);
      if ($response->getStatusCode() !== 200) {
        break;
      }
      $done = (int) ($this->json($response)['percentage'] ?? 0) === 100;
    }
    $this->check("$marker: $who cannot complete the batch", $done);
    $this->send($visitor, $who, "/batch?id=$id&op=finished");
    $expected = implode(',', array_map(fn ($step) => "$marker:$step", range(0, $operations - 1)));
    $messages = $this->json($this->send($visitor, $who, '/worker-isolation/observe'))['messages'];
    $this->check("$marker: $who gets the wrong message", $messages === ["finished $expected"]);
    $log = array_map(fn ($step) => [$step, $uid], range(0, $operations - 1));
    $this->check("$marker: wrong operations or wrong user", $this->log($marker) === $log);
  }

  /**
   * Starts a progressive batch.
   */
  private function start(Client $visitor, string $who, string $marker, string $query = ''): string {
    $response = $this->send($visitor, $who, "/worker-isolation/batch/progressive?marker=$marker$query");
    parse_str((string) parse_url($response->getHeaderLine('Location'), PHP_URL_QUERY), $values);
    return $values['id'] ?? '0';
  }

  /**
   * Processes a batch until an operation took more than a second.
   */
  private function step(Client $visitor, string $who, string $id): ResponseInterface {
    return $this->send($visitor, $who, "/batch?id=$id&op=do&_format=json", method: 'POST');
  }

  /**
   * Returns the executed operations of a batch as step and user ID.
   */
  private function log(string $marker): array {
    $log = $this->container->get('keyvalue')->get('worker_isolation_test')->get('log', []);
    $log = array_filter($log, fn ($entry) => $entry['marker'] === $marker);
    return array_values(array_map(fn ($entry) => [$entry['step'], $entry['uid']], $log));
  }

  /**
   * Decodes a JSON response.
   */
  private function json(ResponseInterface $response): array {
    $missing = ['uid' => NULL, 'batch' => NULL, 'messages' => NULL];
    return (json_decode((string) $response->getBody(), TRUE) ?: []) + $missing;
  }

  /**
   * Records a violation if a condition is not met.
   */
  private function check(string $label, bool $ok): void {
    if (!$ok) {
      $this->violations[] = $label;
    }
  }

  /**
   * Logs in visitor A.
   */
  private function prepare(): void {
    $account = $this->drupalCreateUser();
    $this->uid = (int) $account->id();
    $this->a = $this->visitor();
    $credentials = ['name' => $account->getAccountName(), 'pass' => $account->passRaw];
    $response = $this->send($this->a, 'A', '/user/login?_format=json', ['json' => $credentials], 'POST');
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    $this->assertSame($this->uid, $this->json($this->send($this->a, 'A', '/worker-isolation/observe'))['uid']);
  }

}
