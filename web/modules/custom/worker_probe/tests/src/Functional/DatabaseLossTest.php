<?php

declare(strict_types=1);

namespace Drupal\Tests\worker_probe\Functional;

use Drupal\Core\Database\Database;
use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Process\Process;

/**
 * Tests requests that lose the connection to the database, and the next ones.
 */
#[Group('worker_probe')]
#[RunTestsInSeparateProcesses]
class DatabaseLossTest extends WorkerIsolationTestBase {

  /**
   * The proxy between the site and its database.
   */
  private ?Process $proxy = NULL;

  /**
   * The file that controls the proxy.
   */
  private string $state;

  /**
   * The port of the proxy.
   */
  private int $port;

  /**
   * A logged-in visitor.
   */
  private Client $user;

  /**
   * The user ID of the logged-in visitor.
   */
  private int $uid;

  /**
   * Differences from what classic mode promises.
   */
  private array $problems = [];

  /**
   * Tests a connection that was lost while the worker had nothing to do.
   */
  public function testIdle(): void {
    $this->prepare();
    $first = $this->report('before');
    $this->proxy('drop');
    $second = $this->report('after one loss');
    if ($first && $second && $first['connection'] === $second['connection']) {
      $this->problems[] = 'The connection was not lost';
    }
    // Lose it twice in a row, and let a request write first.
    $this->proxy('drop');
    $this->write('plain', 'idle', 200);
    $this->rows('idle', 1);
    $this->report('after a write');

    // Without a database, every request fails. With one, the next one works.
    $this->proxy('down');
    foreach (['first', 'second'] as $which) {
      if (($status = $this->send($this->user, 'down', '/worker-isolation/database', replaced: NULL)->getStatusCode()) !== 500) {
        $this->problems[] = "The $which request without a database has status $status";
      }
    }
    $this->proxy('up');
    $this->report('after the database came back', NULL);
    $this->assertSame([], $this->problems);
  }

  /**
   * Tests a connection that is lost during a request.
   */
  public function testDuringRequest(): void {
    $this->prepare();
    // The rows that must exist after each failure.
    $expected = [
      // The server never got the query.
      'query' => ['' => 0],
      // The server ran the query, and the site cannot know that.
      'reply' => ['' => 1],
      'transaction' => ['outer' => 0, 'inner' => 0, 'lost' => 0],
      'caught' => ['before' => 0, 'lost' => 0, 'after' => 0],
      'commit' => ['' => 1],
    ];
    foreach ($expected as $kind => $rows) {
      $this->write($kind, $kind, 500);
      // The worker continues, with a new connection.
      $this->report("after $kind");
      $this->write('plain', $kind . 'next', 200);
      foreach ($rows + ['next' => 1] as $suffix => $count) {
        $this->rows($kind . $suffix, $count);
      }
    }
    $this->assertSame([], $this->problems);
  }

  /**
   * Tests that the checks detect a statement that runs twice.
   */
  public function testRetryControl(): void {
    $this->prepare();
    $this->container->get('state')->set('worker_isolation_test.fault', 'retry');
    $this->write('query', 'query', 200);
    $this->rows('query', 1);
    $this->assertSame([], $this->problems);
    $this->write('reply', 'reply', 200);
    $this->rows('reply', 1);
    $this->assertSame(['There are 2 rows "reply" instead of 1'], $this->problems);
  }

  /**
   * Checks that a visitor gets a normal page.
   */
  private function report(string $when, ?bool $replaced = FALSE): ?array {
    $result = NULL;
    foreach ([[$this->user, $this->uid], [$this->visitor(), 0]] as [$client, $uid]) {
      $response = $this->send($client, 'report', '/worker-isolation/database', replaced: $replaced);
      $data = json_decode((string) $response->getBody(), TRUE);
      if ($response->getStatusCode() !== 200 || ($data['uid'] ?? NULL) !== $uid) {
        $this->problems[] = "User $uid gets status {$response->getStatusCode()} as user " . ($data['uid'] ?? 'unknown') . " $when";
      }
      elseif ($data['transaction']) {
        $this->problems[] = "User $uid is in a transaction $when";
      }
      $result ??= $data;
    }
    return $result;
  }

  /**
   * Sends a request that writes.
   */
  private function write(string $kind, string $marker, int $expected): void {
    $status = $this->send($this->user, 'write', "/worker-isolation/database/$kind?marker=$marker", replaced: NULL)->getStatusCode();
    if ($status !== $expected) {
      $this->problems[] = "The request $marker has status $status instead of $expected";
    }
  }

  /**
   * Checks the number of rows, without the proxy.
   */
  private function rows(string $marker, int $expected): void {
    $count = (int) Database::getConnection()->select('worker_isolation_rows')->condition('marker', $marker)->countQuery()->execute()->fetchField();
    if ($count !== $expected) {
      $this->problems[] = "There are $count rows \"$marker\" instead of $expected";
    }
  }

  /**
   * Changes the state of the proxy.
   */
  private function proxy(string $state): void {
    file_put_contents($this->state, $state);
    for ($i = 0; $i < 200; $i++) {
      usleep(25000);
      $open = @stream_socket_client("tcp://127.0.0.1:$this->port", timeout: 0.1);
      if (trim(file_get_contents($this->state)) !== 'drop' && (bool) $open === ($state !== 'down')) {
        return;
      }
    }
    $this->fail("The proxy is not $state: " . $this->proxy->getErrorOutput());
  }

  /**
   * Connects the site to its database through the proxy.
   */
  private function prepare(): void {
    $info = Database::getConnectionInfo()['default'];
    if (Database::getConnection()->databaseType() !== 'mysql') {
      $this->markTestSkipped('The proxy only knows the protocol of MySQL.');
    }
    Database::getConnection()->schema()->createTable('worker_isolation_rows', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'marker' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
        'failure' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $account = $this->drupalCreateUser();
    $this->uid = (int) $account->id();

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $this->port = (int) substr(strrchr(stream_socket_get_name($socket, FALSE), ':'), 1);
    fclose($socket);
    $this->state = tempnam(sys_get_temp_dir(), 'proxy-');
    $script = dirname(__DIR__, 2) . '/modules/worker_isolation_test/database-proxy.php';
    $this->proxy = new Process([
      'php',
      $script,
      (string) $this->port,
      $info['host'],
      (string) ($info['port'] ?: 3306),
      $this->state,
    ]);
    $this->proxy->setTimeout(NULL)->start();
    $this->proxy('up');

    $settings = "$this->siteDirectory/settings.php";
    chmod($this->siteDirectory, 0777);
    chmod($settings, 0666);
    file_put_contents($settings, "\n\$databases['default']['default']['host'] = '127.0.0.1';\n\$databases['default']['default']['port'] = '$this->port';\n", FILE_APPEND);
    $this->startServer();
    $this->user = $this->visitor();
    $this->logIn($this->user, $account);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    parent::tearDown();
    $this->proxy?->stop();
  }

}
