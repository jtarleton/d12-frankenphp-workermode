<?php

declare(strict_types=1);

namespace Drupal\Tests\worker_probe\Functional;

use Random\Engine\Mt19937;
use Random\Randomizer;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Pool;
use GuzzleHttp\Promise\Coroutine;
use GuzzleHttp\Promise\PromiseInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;

/**
 * Tests several workers and visitors at the same time.
 *
 * WORKER_ISOLATION_SEED and WORKER_ISOLATION_REQUESTS repeat or extend a run.
 */
#[Group('worker_probe')]
#[RunTestsInSeparateProcesses]
class ConcurrencyTest extends WorkerIsolationTestBase {

  /**
   * The highest number of simultaneous requests.
   */
  private const int CONCURRENCY = 16;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'path_alias', 'field', 'text'];

  /**
   * {@inheritdoc}
   */
  protected int $workers = 4;

  /**
   * One client for all visitors, because only that sends requests in parallel.
   */
  private Client $client;

  /**
   * The visitors, keyed by name.
   *
   * @var array<string, array{jar: \GuzzleHttp\Cookie\CookieJar, uid: int, mail: string, administrator: bool, editor: bool}>
   */
  private array $visitors = [];

  /**
   * The number of responses per worker.
   */
  private array $boots = [];

  /**
   * The number of responses per error message.
   */
  private array $errors = [];

  /**
   * The memory of the server in MiB, ten times per run.
   */
  private array $memory = [];

  /**
   * Differences from what one visitor at a time gets.
   */
  private array $problems = [];

  /**
   * Tests visitors with other permissions, in a random order.
   */
  public function testVisitors(): void {
    $this->prepare();
    $requests = (int) (getenv('WORKER_ISOLATION_REQUESTS') ?: 1000);
    $this->mixed($requests);
    $this->finish($requests);
  }

  /**
   * Tests the same visitors while other requests fail.
   */
  public function testFailures(): void {
    $this->prepare();
    $requests = (int) (getenv('WORKER_ISOLATION_REQUESTS') ?: 600);
    $this->mixed($requests, TRUE);
    $this->finish($requests);
  }

  /**
   * Tests that the checks detect a wrong identity.
   */
  public function testIdentityControl(): void {
    $this->prepare();
    $this->container->get('state')->set('worker_isolation_test.fault', 'identity');
    $this->mixed(200);
    $wrong = array_filter($this->problems, fn ($problem) => str_contains($problem, ' uid is '));
    self::isWorker() ? $this->assertNotEmpty($wrong) : $this->assertSame([], $this->problems);
  }

  /**
   * Tests that the requests really overlap.
   */
  public function testOverlapControl(): void {
    $this->prepare();
    $this->container->get('state')->set('worker_isolation_test.fault', 'shared');
    $this->mixed(200);
    $this->assertNotEmpty(array_filter($this->problems, fn ($problem) => str_contains($problem, ' marker is ')));
  }

  /**
   * Tests that every worker knows about a change as soon as it was made.
   */
  public function testChanges(): void {
    $this->prepare();
    $site = $this->everywhere();
    $expected = $site[0];
    $changes = [
      'config' => ['config' => 'Changed'],
      'permission' => ['permission' => TRUE, 'current permission' => TRUE],
      'revoke' => ['permission' => FALSE, 'current permission' => FALSE],
      'node' => ['node' => 'Changed'],
      'alias' => ['alias' => '/changed'],
      'state' => ['state' => 'Changed'],
      'blocked' => ['blocked' => TRUE],
      'type' => ['type' => 'Changed'],
      'field' => ['field' => TRUE],
      'value' => ['value' => 'Changed'],
      'menu' => ['menu' => TRUE],
      'published' => ['published' => FALSE],
      'module' => ['module' => TRUE, 'route' => 1],
      'uninstall' => ['module' => FALSE, 'route' => 0],
      'theme' => ['theme' => 'default_admin'],
    ];
    foreach ($changes as $kind => $change) {
      $response = $this->client->get("/worker-isolation/change-site/$kind", $this->options());
      if ($response->getStatusCode() !== 200) {
        $this->problems[] = "$kind: the change has status {$response->getStatusCode()}";
        continue;
      }
      $expected = $change + $expected;
      foreach ($this->everywhere() as $site) {
        foreach ($expected as $key => $value) {
          if (($site[$key] ?? NULL) !== $value) {
            $this->problems[] = "$kind: $key is " . json_encode($site[$key] ?? NULL) . ' instead of ' . json_encode($value);
          }
        }
      }
    }

    // A session that one worker ends must not work in another one.
    $jar = $this->visitors['editor one']['jar'];
    $old = new CookieJar(FALSE, $jar->toArray());
    $this->container->get('database')->delete('sessions')->condition('uid', $this->visitors['editor one']['uid'])->execute();
    foreach ($this->everywhere('/worker-isolation/visitor', $old) as $visitor) {
      if ($visitor['uid'] !== 0) {
        $this->problems[] = 'A session still works after it was deleted';
      }
    }
    $this->assertSame([], array_values(array_unique($this->problems)));
  }

  /**
   * Tests that the checks detect a worker that keeps an old setting.
   */
  public function testStaleControl(): void {
    $this->prepare();
    $this->container->get('state')->set('worker_isolation_test.fault', 'stale');
    $this->everywhere();
    $this->client->get('/worker-isolation/change-site/config', $this->options());
    $names = array_column($this->everywhere(), 'config');
    self::isWorker() ? $this->assertNotContains('Changed', $names) : $this->assertSame(['Changed'], array_values(array_unique($names)));
  }

  /**
   * Tests visitors while modules are installed and caches are cleared.
   */
  public function testRebuild(): void {
    $this->prepare();
    $requests = (int) (getenv('WORKER_ISOLATION_REQUESTS') ?: 800);
    $this->mixed($requests, changes: ['module', 'flush', 'uninstall', 'flush']);
    $this->finish($requests);
  }

  /**
   * Tests visitors who save something at the same time.
   */
  public function testWrites(): void {
    $this->prepare();
    $expected = [];
    $requests = function () use (&$expected): \Generator {
      for ($i = 0; $i < 120; $i++) {
        $name = ['editor one', 'editor two', 'administrator'][$i % 3];
        $visitor = $this->visitors[$name];
        $marker = "node$i";
        $expected[$marker] = $visitor['uid'];
        yield fn () => $this->get("/worker-isolation/create?marker=$marker", $visitor['jar'])->then(function (ResponseInterface $response) use ($marker, $visitor): void {
          $data = json_decode((string) $response->getBody(), TRUE);
          if ($response->getStatusCode() !== 200 || $data['title'] !== $marker || $data['uid'] !== $visitor['uid']) {
            $this->problems[] = "$marker: status {$response->getStatusCode()} " . json_encode($data);
          }
        });
      }
    };
    $this->parallel($requests());
    $nodes = $this->container->get('database')->select('node_field_data', 'n')->fields('n', ['title', 'uid'])->condition('title', 'node%', 'LIKE')->execute()->fetchAllKeyed();
    $this->assertCount(120, $nodes);
    $this->assertEquals($expected, $nodes);
    $this->finish();
  }

  /**
   * Tests visitors who each run their own batch at the same time.
   */
  public function testBatches(): void {
    $this->prepare();
    $batches = function (): \Generator {
      for ($i = 0; $i < 10; $i++) {
        $name = array_keys($this->visitors)[$i % 5];
        // One visitor can have several batches, in several sessions.
        $visitor = $this->visitors[$name];
        if ($i >= 5) {
          $visitor = ['uid' => 0, 'jar' => new CookieJar()] + $visitor;
        }
        yield fn () => $this->batch("batch$i", $visitor);
      }
    };
    $this->parallel($batches());
    $this->finish();
  }

  /**
   * Runs one batch.
   */
  private function batch(string $marker, array $visitor): PromiseInterface {
    return Coroutine::of(function () use ($marker, $visitor): \Generator {
      $response = yield $this->get("/worker-isolation/batch/progressive?marker=$marker&operations=3", $visitor['jar']);
      parse_str((string) parse_url($response->getHeaderLine('Location'), PHP_URL_QUERY), $query);
      $id = $query['id'] ?? 0;
      $percentage = 0;
      for ($i = 0; $i < 5 && $percentage !== 100; $i++) {
        $response = yield $this->client->requestAsync('POST', "/batch?id=$id&op=do&_format=json", $this->options($visitor['jar']));
        $body = (string) $response->getBody();
        $percentage = (int) (json_decode($body, TRUE)['percentage'] ?? 0);
        if (preg_match_all('/batch\d/', $body, $matches) && array_diff($matches[0], [$marker])) {
          $this->problems[] = "$marker: the progress shows another batch: $body";
        }
      }
      yield $this->get("/batch?id=$id&op=finished", $visitor['jar']);
      $response = yield $this->get('/worker-isolation/observe', $visitor['jar']);
      $data = json_decode((string) $response->getBody(), TRUE);
      if ($data['messages'] !== ["finished $marker:0,$marker:1,$marker:2"] || $data['uid'] !== $visitor['uid'] || $data['batch']) {
        $this->problems[] = "$marker: " . json_encode($data);
      }
    });
  }

  /**
   * Sends requests of all visitors in a random order.
   */
  private function mixed(int $count, bool $failures = FALSE, array $changes = []): void {
    $random = new Randomizer(new Mt19937($this->seed()));
    $requests = function () use ($count, $failures, $changes, $random): \Generator {
      for ($i = 0; $i < $count; $i++) {
        if ($i % intdiv($count, 10) === 0) {
          $this->memory[] = $this->serverMemory();
        }
        if ($changes && $i % 100 === 50) {
          $kind = $changes[intdiv($i, 100) % count($changes)];
          yield fn () => $this->get("/worker-isolation/change-site/$kind", new CookieJar())->then(function (ResponseInterface $response) use ($kind): void {
            if ($response->getStatusCode() !== 200) {
              $this->problems[] = "$kind: the change has status {$response->getStatusCode()}";
            }
          });
        }
        if ($failures && $random->getInt(1, 10) === 1) {
          yield $this->failure(['throw', 'exit', 'escape'][$random->getInt(0, 2)], $random->getInt(0, 1) ? 'administrator' : 'visitor one');
        }
        $name = array_keys($this->visitors)[$random->getInt(0, 4)];
        yield match ($random->getInt(1, 6)) {
          1 => fn () => $this->page($name, '/node/1', $this->visitors[$name]['administrator'] ? 200 : 403),
          2 => fn () => $this->page($name, '/node/2', 200),
          3 => fn () => $this->page($name, '/node/2/edit', $this->visitors[$name]['administrator'] || $name === 'editor one' ? 200 : 403),
          4 => fn () => $this->page($name, "/user/{$this->visitors[$name]['uid']}/edit", $this->visitors[$name]['uid'] ? 200 : 403),
          default => fn () => $this->visit($name, "m$i"),
        };
      }
    };
    $this->parallel($requests());
  }

  /**
   * Sends a request that fails.
   */
  private function failure(string $kind, string $name): \Closure {
    $options = $this->options($this->visitors[$name]['jar']);
    if ($kind === 'escape') {
      $options['headers']['X-Isolation-Escape'] = 'error';
      return fn () => $this->client->getAsync('/worker-isolation/visitor', $options)->otherwise(fn () => NULL);
    }
    return fn () => $this->client->getAsync("/worker-isolation/ending/$kind", $options)->otherwise(fn () => NULL);
  }

  /**
   * Requests a page and checks that it belongs to the visitor.
   */
  private function page(string $name, string $path, int $status): PromiseInterface {
    // Use both the page that is in the cache and one that is not.
    $path .= random_int(0, 1) ? '' : '?' . bin2hex(random_bytes(4));
    return $this->get($path, $this->visitors[$name]['jar'])->then(function (ResponseInterface $response) use ($name, $path, $status): void {
      $this->record($response);
      if ($response->getStatusCode() !== $status) {
        $this->problems[] = "$name: $path has status {$response->getStatusCode()} instead of $status";
      }
      foreach ($this->visitors as $other => $visitor) {
        if ($visitor['mail'] && $other !== $name && str_contains((string) $response->getBody(), $visitor['mail'])) {
          $this->problems[] = "$name: $path contains the address of $other";
        }
      }
      if ($status === 200 && str_ends_with($path, '/edit') && str_starts_with($path, '/user') && !str_contains((string) $response->getBody(), $this->visitors[$name]['mail'])) {
        $this->problems[] = "$name: $path does not contain the own address";
      }
    });
  }

  /**
   * Requests the report about the visitor and checks it.
   */
  private function visit(string $name, string $marker): PromiseInterface {
    return $this->get("/worker-isolation/visitor?marker=$marker", $this->visitors[$name]['jar'])->then(function (ResponseInterface $response) use ($name, $marker): void {
      $this->record($response);
      $data = json_decode((string) $response->getBody(), TRUE);
      $expected = [
        'marker' => $marker,
        'same' => TRUE,
        'session' => str_replace(' ', '', $name),
        'store' => str_replace(' ', '', $name),
        'path' => '/worker-isolation/visitor',
        'query' => $marker,
        'theme' => 'stark',
      ] + $this->visitors[$name];
      unset($expected['jar']);
      foreach ($expected as $key => $value) {
        if (($data[$key] ?? NULL) !== $value) {
          $this->problems[] = "$name: $key is " . json_encode($data[$key] ?? NULL) . ' instead of ' . json_encode($value) . " (status {$response->getStatusCode()})";
        }
      }
    });
  }

  /**
   * Requests a page from every worker, and returns the data.
   */
  private function everywhere(string $path = '/worker-isolation/site', ?CookieJar $jar = NULL): array {
    $sites = [];
    for ($i = 0; $i < 20 && count($sites) < $this->workers; $i++) {
      $save = function (ResponseInterface $response) use (&$sites): void {
        $boot = $response->getHeaderLine('X-Isolation-Boot') ?: count($sites);
        $sites[$boot] = json_decode((string) $response->getBody(), TRUE) ?? ['status' => $response->getStatusCode()];
      };
      $this->parallel(array_fill(0, $this->workers * 2, fn () => $this->get($path, $jar ?? new CookieJar())->then($save)));
    }
    $this->assertGreaterThanOrEqual($this->workers, count($sites));
    return array_values($sites);
  }

  /**
   * Runs requests in parallel.
   */
  private function parallel(iterable $requests): void {
    $pool = new Pool($this->client, $requests, [
      'concurrency' => self::CONCURRENCY,
      'rejected' => function (\Throwable $reason): void {
        $this->problems[] = 'A request failed: ' . $reason->getMessage();
      },
    ]);
    $pool->promise()->wait();
  }

  /**
   * Sends a GET request.
   */
  private function get(string $path, CookieJar $jar): PromiseInterface {
    return $this->client->getAsync($path, $this->options($jar));
  }

  /**
   * Gets the options of a request.
   */
  private function options(?CookieJar $jar = NULL): array {
    return [
      'cookies' => $jar ?? new CookieJar(),
      'headers' => ['User-Agent' => drupal_generate_test_ua($this->databasePrefix)],
    ];
  }

  /**
   * Counts a response for its worker.
   */
  private function record(ResponseInterface $response): void {
    if ($response->getStatusCode() >= 500) {
      $message = trim(preg_replace('/\s+/', ' ', strip_tags((string) $response->getBody())));
      $this->errors[substr($message, 0, 300)] = ($this->errors[substr($message, 0, 300)] ?? 0) + 1;
    }
    if ($boot = $response->getHeaderLine('X-Isolation-Boot')) {
      $this->boots[$boot] = ($this->boots[$boot] ?? 0) + 1;
    }
  }

  /**
   * Gets the seed for the order of the requests.
   */
  private function seed(): int {
    return (int) (getenv('WORKER_ISOLATION_SEED') ?: 3626107);
  }

  /**
   * Checks that there are no problems, and saves a summary.
   */
  private function finish(int $requests = 0): void {
    if ($directory = getenv('WORKER_ISOLATION_RESULTS')) {
      $mode = self::isWorker() ? 'worker' : 'classic';
      file_put_contents("$directory/{$this->name()}-$mode.json", json_encode([
        'seed' => $this->seed(),
        'requests' => $requests,
        'concurrency' => self::CONCURRENCY,
        'responses per worker' => self::isWorker() ? array_values($this->boots) : count($this->boots),
        'memory in MiB' => implode(' ', $this->memory),
        'errors' => $this->errors,
        'problems' => array_count_values($this->problems),
      ], JSON_PRETTY_PRINT));
    }
    if ($requests && self::isWorker()) {
      $this->assertGreaterThanOrEqual($this->workers, count($this->boots), 'All workers took part.');
      $this->assertLessThan($requests / 2, count($this->boots), 'Workers were reused.');
    }
    $this->assertSame([], array_values(array_unique($this->problems)));
  }

  /**
   * Creates the content and logs in the visitors.
   */
  private function prepare(): void {
    $this->drupalCreateContentType(['type' => 'page']);
    $accounts = [
      'visitor one' => NULL,
      'visitor two' => NULL,
      'editor one' => $this->drupalCreateUser(['access content', 'edit own page content', 'create page content']),
      'editor two' => $this->drupalCreateUser(['access content', 'edit own page content', 'create page content']),
      'administrator' => $this->drupalCreateUser(['access content', 'administer nodes', 'bypass node access']),
    ];
    Role::load('anonymous')->grantPermission('access content')->save();
    $this->drupalCreateNode(['type' => 'page', 'title' => 'First', 'uid' => 1, 'status' => 0]);
    $this->drupalCreateNode(['type' => 'page', 'title' => 'Second', 'uid' => $accounts['editor one']->id()]);
    if ($this->name() === 'testChanges') {
      $this->container->get('entity_type.manager')->getStorage('node')->load(1)->setPublished()->save();
    }
    $this->client = new Client([
      'base_uri' => $this->baseUrl,
      'handler' => HandlerStack::create(new CurlMultiHandler()),
      'http_errors' => FALSE,
      'allow_redirects' => FALSE,
      'timeout' => 60,
    ]);
    foreach ($accounts as $name => $account) {
      $jar = new CookieJar();
      if ($account instanceof UserInterface) {
        $credentials = ['name' => $account->getAccountName(), 'pass' => $account->passRaw];
        $response = $this->client->post('/user/login?_format=json', ['json' => $credentials] + $this->options($jar));
        $this->assertSame(200, $response->getStatusCode());
      }
      $this->visitors[$name] = [
        'jar' => $jar,
        'uid' => (int) $account?->id(),
        'mail' => (string) $account?->getEmail(),
        'administrator' => $name === 'administrator',
        'editor' => str_starts_with($name, 'editor'),
      ];
      $response = $this->client->get('/worker-isolation/visitor?remember=1&marker=' . str_replace(' ', '', $name), $this->options($jar));
      $this->assertSame(200, $response->getStatusCode());
    }
  }

}
