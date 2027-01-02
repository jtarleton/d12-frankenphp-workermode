<?php

declare(strict_types=1);

use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Event\TestRunner\ChildProcessFinished;
use PHPUnit\Event\TestRunner\ChildProcessFinishedSubscriber;
use PHPUnit\Event\TestRunner\ChildProcessStarted;
use PHPUnit\Event\TestRunner\ChildProcessStartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Gives each browser test its own server, in worker mode or classic mode.
 *
 * Every test installs its own site, and a worker serves one site. A browser
 * test runs in a child process, which waits for its code until PHPUnit has
 * announced it. This starts the server in between, so no test has to change.
 *
 * Environment: SUITE_CADDYFILE, SUITE_PORT, SUITE_LOG (a path prefix).
 */
final class SuiteServer implements Extension {

  /**
   * The server process.
   *
   * @var resource|null
   */
  private $server = NULL;

  /**
   * The requests of the last child process, until its test is known.
   */
  private array $counts = [];

  /**
   * The last finished test, until its requests are known.
   */
  private ?string $test = NULL;

  /**
   * {@inheritdoc}
   */
  public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void {
    if (!getenv('SUITE_CADDYFILE')) {
      return;
    }
    register_shutdown_function($this->stop(...));
    $facade->registerSubscribers(
      new class($this) implements ChildProcessStartedSubscriber {

        public function __construct(private SuiteServer $suite) {}

        public function notify(ChildProcessStarted $event): void {
          $this->suite->start();
        }

      },
      new class($this) implements ChildProcessFinishedSubscriber {

        public function __construct(private SuiteServer $suite) {}

        public function notify(ChildProcessFinished $event): void {
          $this->suite->stop();
        }

      },
      new class($this) implements FinishedSubscriber {

        public function __construct(private SuiteServer $suite) {}

        public function notify(Finished $event): void {
          $this->suite->record($event->test()->id());
        }

      },
    );
  }

  /**
   * Starts a server and waits until it accepts connections.
   */
  public function start(): void {
    $this->stop();
    $access = getenv('SUITE_LOG') . '.access';
    @unlink($access);
    $log = ['file', getenv('SUITE_LOG') . '.server', 'a'];
    $command = ['frankenphp', 'run', '--config', getenv('SUITE_CADDYFILE'), '--adapter', 'caddyfile'];
    $this->server = proc_open($command, [['file', '/dev/null', 'r'], $log, $log], $pipes);
    for ($i = 0; $i < 400; $i++) {
      if ($socket = @fsockopen('127.0.0.1', (int) getenv('SUITE_PORT'), timeout: 0.1)) {
        fclose($socket);
        return;
      }
      usleep(25000);
    }
    fwrite(STDERR, "SUITE: the server did not start\n");
  }

  /**
   * Stops the server and counts its requests.
   */
  public function stop(): void {
    if (!$this->server) {
      return;
    }
    proc_terminate($this->server);
    for ($i = 0; $i < 200 && proc_get_status($this->server)['running']; $i++) {
      usleep(25000);
    }
    proc_terminate($this->server, 9);
    proc_close($this->server);
    $this->server = NULL;
    $this->counts = ['worker' => 0, 'classic' => 0, 'static' => 0, 'errors' => 0];
    foreach (@file(getenv('SUITE_LOG') . '.access') ?: [] as $line) {
      $entry = json_decode($line, TRUE);
      $this->counts[isset($entry['worker']) ? 'worker' : (isset($entry['classic']) ? 'classic' : 'static')]++;
      $this->counts['errors'] += ($entry['status'] ?? 0) >= 500;
    }
    $this->write();
  }

  /**
   * Remembers which test has finished.
   */
  public function record(string $test): void {
    $this->test = $test;
    $this->write();
  }

  /**
   * Writes down the requests of a test.
   *
   * PHPUnit can announce the end of a test before the end of its process.
   */
  private function write(): void {
    if ($this->counts && $this->test !== NULL) {
      file_put_contents(getenv('SUITE_LOG') . '.requests', json_encode(['test' => $this->test] + $this->counts, JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);
      $this->counts = [];
      $this->test = NULL;
    }
  }

}
