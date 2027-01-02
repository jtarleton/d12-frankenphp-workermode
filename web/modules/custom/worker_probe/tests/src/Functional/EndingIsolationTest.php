<?php

declare(strict_types=1);

namespace Drupal\Tests\worker_probe\Functional;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a request cannot affect the next one, however it ends.
 */
#[Group('worker_probe')]
#[RunTestsInSeparateProcesses]
class EndingIsolationTest extends WorkerIsolationTestBase {

  /**
   * The expected status per ending, as in classic mode.
   *
   * NULL skips the check. PHP answers a fatal error with 200 if it displays
   * errors. An error while sending then gives 500 in classic mode, but 200 in
   * a worker, because the runner sends the response and not the kernel.
   */
  private const array ENDINGS = [
    'normal' => 200,
    'throw' => 500,
    'exit' => 200,
    'memory' => NULL,
    'timeout' => NULL,
    'stream' => NULL,
    'fragment' => NULL,
    'terminate' => 200,
    'shutdown' => 200,
    'disconnect' => NULL,
    'escape-error' => 500,
    'escape-exception' => 500,
    'escape-http' => 503,
    'escape-before' => 500,
  ];

  /**
   * Visitor A, who is logged in.
   */
  private Client $a;

  /**
   * The user ID of visitor A.
   */
  private int $uid;

  /**
   * Tests all endings.
   */
  public function testEndings(): void {
    $this->prepare();
    $results = $problems = [];
    foreach (self::ENDINGS as $ending => $status) {
      $this->startServer();
      [$results[$ending], $problem] = $this->end($ending, $status);
      $problems = array_merge($problems, $problem);
    }
    if ($directory = getenv('WORKER_ISOLATION_RESULTS')) {
      $mode = self::isWorker() ? 'worker' : 'classic';
      file_put_contents("$directory/endings-$mode.json", json_encode($results, JSON_PRETTY_PRINT));
    }
    $this->assertSame([], $problems);
  }

  /**
   * Tests that the checks detect cleanup that runs during the next request.
   */
  public function testLateCleanupControl(): void {
    $this->prepare();
    $this->container->get('state')->set('worker_isolation_test.fault', 'late');
    [, $problems] = $this->end('normal', 200);
    $this->assertContains('normal: cleanup of A did not run before B', $problems);
    if (self::isWorker()) {
      $this->assertContains('normal: cleanup of A ran during the request of B', $problems);
    }
  }

  /**
   * Ends a request of A in some way and then sends one of B.
   *
   * @return array
   *   The observations and the problems.
   */
  private function end(string $ending, ?int $status): array {
    $problems = [];
    $marker = str_replace('-', '', $ending);
    $storage = $this->container->get('keyvalue')->get('worker_isolation_test');
    // Warm up, so that the worker has handled a request of A.
    $this->send($this->a, 'A', '/worker-isolation/observe');
    $boot = $this->lastWorker['boot'];
    $escape = str_starts_with($ending, 'escape-') ? substr($ending, 7) : NULL;
    $options = $escape ? ['headers' => ['X-Isolation-Escape' => $escape]] : [];
    if ($ending === 'disconnect') {
      $options['timeout'] = 0.5;
    }
    $actual = $body = NULL;
    try {
      $path = '/worker-isolation/ending/' . ($escape ? 'normal' : $ending) . "?marker=$marker";
      $response = $this->send($this->a, 'A', $path, $options, replaced: NULL);
      $actual = $response->getStatusCode();
      $body = (string) $response->getBody();
    }
    catch (GuzzleException $e) {
      $actual = $e::class;
    }
    // Give the server time to finish the request of A.
    usleep($ending === 'disconnect' ? 1500000 : 200000);
    $before = $storage->get("cleanup:$marker");
    $response = $this->send($this->visitor(), 'B', '/worker-isolation/observe', replaced: NULL);
    usleep(100000);
    $after = $storage->get("cleanup:$marker");

    if ($status !== NULL && $actual !== $status) {
      $problems[] = "$ending: status is $actual instead of $status";
    }
    // The request ends before its controller, so there is no cleanup.
    if ($ending !== 'escape-before') {
      if ($before === NULL) {
        $problems[] = "$ending: cleanup of A did not run before B";
      }
      if ($before === NULL && $after !== NULL) {
        $problems[] = "$ending: cleanup of A ran during the request of B";
      }
      if ($after !== NULL && $after['uid'] !== $this->uid) {
        $problems[] = "$ending: cleanup of A ran as user {$after['uid']}";
      }
    }
    if ($ending === 'disconnect' && $storage->get("reached:$marker") === NULL) {
      $problems[] = "$ending: the request of A did not continue on the server";
    }
    $observed = json_decode((string) $response->getBody(), TRUE);
    $expected = ['uid' => 0, 'batch' => [], 'messages' => [], 'parent' => NULL];
    if ($response->getStatusCode() !== 200 || $observed !== $expected) {
      $problems[] = "$ending: B got {$response->getStatusCode()} " . json_encode($observed);
    }
    return [
      [
        'status' => $actual,
        'body' => $body === NULL ? NULL : substr(trim(strip_tags($body)), 0, 60),
        'cleanup before B' => $before,
        'cleanup after B' => $after,
        'aborted' => $storage->get("aborted:$marker"),
        'second' => $storage->get("cleanup:{$marker}second"),
        'worker replaced' => $this->lastWorker['boot'] !== $boot,
      ],
      $problems,
    ];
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
    $this->assertSame(200, $response->getStatusCode());
  }

}
