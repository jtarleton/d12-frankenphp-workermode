<?php

declare(strict_types=1);

namespace Drupal\Tests\worker_probe\Functional;

use Behat\Mink\Session;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\UserInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Process\Process;

/**
 * Runs the real front controller in an isolated FrankenPHP server.
 *
 * WORKER_ISOLATION_MODE selects "worker" (one worker, the default) or
 * "classic". Each test installs its own site, so both modes start with
 * equivalent state.
 */
abstract class WorkerIsolationTestBase extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['worker_isolation_test'];

  /**
   * The number of workers.
   */
  protected int $workers = 1;

  /**
   * The FrankenPHP process.
   */
  private ?Process $server = NULL;

  /**
   * The Caddyfile of the server.
   */
  private string $caddyfile;

  /**
   * The boot identifier and counter of the last response.
   */
  protected array $lastWorker = [];

  /**
   * One entry per request, as evidence.
   */
  protected array $trace = [];

  /**
   * Whether the server reuses a worker.
   */
  protected static function isWorker(): bool {
    return (getenv('WORKER_ISOLATION_MODE') ?: 'worker') === 'worker';
  }

  /**
   * {@inheritdoc}
   */
  protected function setupBaseUrl(): void {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, FALSE);
    fclose($socket);
    $previous = getenv('SIMPLETEST_BASE_URL');
    putenv('SIMPLETEST_BASE_URL=http://' . $address);
    parent::setupBaseUrl();
    putenv($previous === FALSE ? 'SIMPLETEST_BASE_URL' : 'SIMPLETEST_BASE_URL=' . $previous);
  }

  /**
   * {@inheritdoc}
   */
  protected function initMink(): Session {
    $worker = self::isWorker() ? "worker {$this->root}/index.php {$this->workers}" : '';
    $this->caddyfile = tempnam(sys_get_temp_dir(), 'isolation-');
    file_put_contents($this->caddyfile, "{\n admin off\n auto_https off\n frankenphp {\n  $worker\n }\n}\n{$this->baseUrl} {\n root * {$this->root}\n rewrite * /index.php\n php\n}\n");
    $this->startServer();
    return parent::initMink();
  }

  /**
   * {@inheritdoc}
   */
  protected function initFrontPage(): void {}

  /**
   * Starts or restarts the server, which boots a new worker.
   */
  protected function startServer(): void {
    $this->server?->stop();
    // Do not inherit the worker of the development site.
    $command = ['frankenphp', 'run', '--config', $this->caddyfile, '--adapter', 'caddyfile'];
    // -1 never replaces a worker, which shows whether its memory grows.
    $environment = ['FRANKENPHP_CONFIG' => FALSE, 'FRANKENPHP_LOOP_MAX' => getenv('WORKER_ISOLATION_LOOP_MAX') ?: '500'];
    $this->server = new Process($command, $this->root, $environment);
    $this->server->start();
    for ($i = 0; $i < 100; $i++) {
      if ($socket = @stream_socket_client('tcp://' . substr($this->baseUrl, 7), timeout: 0.1)) {
        fclose($socket);
        $this->lastWorker = [];
        return;
      }
      usleep(100000);
    }
    $this->fail('The server did not start: ' . $this->server->getErrorOutput());
  }

  /**
   * Gets the memory that the server uses, in MiB.
   */
  protected function serverMemory(): int {
    $status = (string) @file_get_contents('/proc/' . $this->server?->getPid() . '/status');
    return preg_match('/^VmRSS:\s+(\d+)/m', $status, $matches) ? intdiv((int) $matches[1], 1024) : 0;
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->server?->stop();
    if ($file = getenv('WORKER_ISOLATION_EVIDENCE')) {
      $evidence = [
        'mode' => self::isWorker() ? 'worker' : 'classic',
        'test' => $this->name(),
        'trace' => $this->trace,
      ];
      file_put_contents($file, json_encode($evidence) . "\n", FILE_APPEND);
    }
    parent::tearDown();
  }

  /**
   * Creates a visitor with an independent session.
   */
  protected function visitor(): Client {
    return new Client([
      'base_uri' => $this->baseUrl,
      'cookies' => new CookieJar(),
      'http_errors' => FALSE,
      'allow_redirects' => FALSE,
      'timeout' => 30,
    ]);
  }

  /**
   * Sends a request and proves which worker answered it.
   *
   * @param \GuzzleHttp\Client $visitor
   *   The client of the visitor.
   * @param string $who
   *   The name of the visitor in the trace.
   * @param string $path
   *   The path, including the query.
   * @param array $options
   *   (optional) Request options.
   * @param string $method
   *   (optional) The HTTP method.
   * @param bool|null $replaced
   *   (optional) Whether the previous request ended the worker on purpose, or
   *   NULL to accept both.
   *
   * @return \Psr\Http\Message\ResponseInterface
   *   The response.
   */
  protected function send(Client $visitor, string $who, string $path, array $options = [], string $method = 'GET', ?bool $replaced = FALSE): ResponseInterface {
    $correlation = $who . '-' . count($this->trace);
    $options['headers'] = ($options['headers'] ?? []) + [
      'User-Agent' => drupal_generate_test_ua($this->databasePrefix),
      'X-Isolation-Correlation' => $correlation,
    ];
    $response = $visitor->request($method, $path, $options);
    $worker = [
      'boot' => $response->getHeaderLine('X-Isolation-Boot'),
      'count' => (int) $response->getHeaderLine('X-Isolation-Count'),
    ];
    $this->trace[] = [$correlation, "$method $path", $response->getStatusCode(), $response->getHeaderLine('Location')] + $worker;
    if ($worker['boot'] === '') {
      // The request did not reach the end of the middleware.
      return $response;
    }
    $this->assertSame($correlation, $response->getHeaderLine('X-Isolation-Correlation'));
    $this->assertSame((string) (int) self::isWorker(), $response->getHeaderLine('X-Isolation-Worker'));
    if ($this->lastWorker && (!self::isWorker() || $replaced !== NULL)) {
      if (self::isWorker() && !$replaced) {
        $this->assertSame($this->lastWorker['boot'], $worker['boot'], 'The worker was reused.');
        $this->assertGreaterThan($this->lastWorker['count'], $worker['count']);
      }
      else {
        $this->assertNotSame($this->lastWorker['boot'], $worker['boot'], 'A new process state was used.');
      }
    }
    $this->lastWorker = $worker;
    return $response;
  }

  /**
   * Gets a page.
   */
  protected function body(Client $visitor, string $who, string $path): string {
    $response = $this->send($visitor, $who, $path);
    $this->assertSame(200, $response->getStatusCode(), $path . substr((string) $response->getBody(), 0, 500));
    return (string) $response->getBody();
  }

  /**
   * Logs in a visitor.
   */
  protected function logIn(Client $visitor, UserInterface $account): void {
    $credentials = ['name' => $account->getAccountName(), 'pass' => $account->passRaw];
    $response = $this->send($visitor, 'login', '/user/login?_format=json', ['json' => $credentials], 'POST');
    $this->assertSame(200, $response->getStatusCode());
  }

}
