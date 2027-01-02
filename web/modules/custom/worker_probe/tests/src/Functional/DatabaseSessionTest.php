<?php

declare(strict_types=1);

namespace Drupal\Tests\worker_probe\Functional;

use Drupal\Core\Database\Database;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that state of a database connection does not reach the next request.
 */
#[Group('worker_probe')]
#[RunTestsInSeparateProcesses]
class DatabaseSessionTest extends WorkerIsolationTestBase {

  /**
   * Tests state on the database server and in the Database class.
   */
  public function testState(): void {
    $database = Database::getConnection();
    if ($database->databaseType() !== 'mysql') {
      $this->markTestSkipped('The queries are for MySQL.');
    }
    $database->schema()->createTable('worker_isolation_rows', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'marker' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
        'failure' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $a = $this->visitor();
    $b = $this->visitor();
    $report = fn (string $query = ''): ?array => json_decode((string) $this->send($b, 'B', '/worker-isolation/database-session' . $query)->getBody(), TRUE);

    $problems = [];
    foreach (['setting', 'variable', 'table', 'lock', 'transaction', 'active', 'target', 'log'] as $kind) {
      $this->startServer();
      $expected = $report();
      $this->assertSame('"left"', $this->body($a, 'A', "/worker-isolation/database-session/$kind"));
      // The lock of the previous visitor must be free, even if nobody visits.
      for ($i = 0; $i < 20 && $this->isLocked(); $i++) {
        usleep(50000);
      }
      if ($this->isLocked()) {
        $problems[] = "$kind: A still holds its lock";
      }
      $actual = $report("?marker=$kind");
      if (!$actual) {
        $problems[] = "$kind: B gets an error";
      }
      foreach ($actual ? $expected : [] as $name => $value) {
        if ($actual[$name] !== $value) {
          $problems[] = "$kind: $name is " . json_encode($actual[$name]) . ' instead of ' . json_encode($value);
        }
      }
      // The other request must have saved its row, and nothing else.
      $rows = $database->query('SELECT marker FROM {worker_isolation_rows}')->fetchCol();
      if ($rows !== [$kind]) {
        $problems[] = "$kind: the saved rows are " . json_encode($rows);
      }
      $this->startServer();
      $database->delete('worker_isolation_rows')->execute();
    }

    // The same key can have other settings in the next request.
    $this->assertSame('"one"', $this->body($a, 'A', '/worker-isolation/database-session/info?prefix=one'));
    $prefix = $this->body($b, 'B', '/worker-isolation/database-session/info?prefix=two');
    if ($prefix !== '"two"') {
      $problems[] = "info: the prefix is $prefix";
    }
    $this->assertSame([], $problems);
  }

  /**
   * Checks whether any connection holds the lock.
   */
  private function isLocked(): bool {
    $database = Database::getConnection();
    return !$database->query('SELECT IS_FREE_LOCK(:name)', [':name' => $database->getPrefix()])->fetchField();
  }

}
