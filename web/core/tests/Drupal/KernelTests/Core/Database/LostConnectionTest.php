<?php

declare(strict_types=1);

namespace Drupal\KernelTests\Core\Database;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Drupal\TestTools\Attribute\ShareEnvironment;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the replacement of lost connections.
 */
#[CoversMethod(Database::class, 'replaceLostConnections')]
#[Group('Database')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment(FALSE)]
class LostConnectionTest extends DatabaseTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!in_array($this->connection->databaseType(), ['mysql', 'pgsql'], TRUE)) {
      $this->markTestSkipped('This test does not know how to end a connection of this database.');
    }
  }

  /**
   * Tests that only a lost connection is replaced.
   */
  public function testReplaceLostConnections(): void {
    $client = $this->connection->getClientConnection();
    Database::replaceLostConnections();
    $this->assertSame($client, $this->connection->getClientConnection());

    $this->loseConnection();
    $this->assertFalse($this->connection->isClientConnectionAlive());
    Database::replaceLostConnections();
    $this->assertNotSame($client, $this->connection->getClientConnection());
    $this->assertSame($this->connection, Database::getConnection());
    $this->assertSame('4', $this->connection->query('SELECT COUNT(*) FROM {test}')->fetchField());
  }

  /**
   * Tests that nothing remains of a transaction on a lost connection.
   */
  public function testTransaction(): void {
    $called = FALSE;
    $transaction = $this->connection->startTransaction();
    $savepoint = $this->connection->startTransaction();
    $this->connection->insert('test')->fields(['name' => 'Lost', 'age' => 1])->execute();
    $this->connection->transactionManager()->addPostTransactionCallback(function () use (&$called): void {
      $called = TRUE;
    });
    $this->loseConnection();
    try {
      $savepoint->commitOrRelease();
      $this->fail('The savepoint cannot be released.');
    }
    catch (\Exception) {
    }
    unset($savepoint, $transaction);
    $called = FALSE;

    Database::replaceLostConnections();
    $this->assertFalse($this->connection->inTransaction());
    $transaction = $this->connection->startTransaction();
    $this->connection->insert('test')->fields(['name' => 'Kept', 'age' => 2])->execute();
    $transaction->commitOrRelease();
    unset($transaction);
    $this->assertFalse($called, 'A callback of the lost transaction did not run in the next one.');
    $names = $this->connection->select('test')->fields('test', ['name'])->condition('name', ['Lost', 'Kept'], 'IN')->execute()->fetchCol();
    $this->assertSame(['Kept'], $names);
  }

  /**
   * Tests a transaction that is still open when the connection is replaced.
   */
  public function testOpenTransaction(): void {
    $lost = $this->connection->startTransaction();
    $this->connection->insert('test')->fields(['name' => 'Lost', 'age' => 1])->execute();
    $this->loseConnection();
    Database::replaceLostConnections();
    $this->assertFalse($this->connection->inTransaction());

    // The end of the lost transaction does not affect the next one.
    $transaction = $this->connection->startTransaction();
    $this->connection->insert('test')->fields(['name' => 'Rolled back', 'age' => 2])->execute();
    unset($lost);
    $this->assertTrue($this->connection->inTransaction());
    $transaction->rollBack();
    $this->assertSame('4', $this->connection->query('SELECT COUNT(*) FROM {test}')->fetchField());
  }

  /**
   * Makes the database server end the connection.
   */
  private function loseConnection(): void {
    [$id, $kill] = match ($this->connection->databaseType()) {
      'mysql' => ['SELECT CONNECTION_ID()', 'KILL '],
      'pgsql' => ['SELECT pg_backend_pid()', 'SELECT pg_terminate_backend('],
    };
    $id = (int) $this->connection->query($id)->fetchField();
    Database::addConnectionInfo('killer', 'default', Database::getConnectionInfo()['default']);
    $killer = Database::getConnection('default', 'killer');
    $this->assertInstanceOf(Connection::class, $killer);
    $killer->query($kill . $id . (str_ends_with($kill, '(') ? ')' : ''));
    for ($i = 0; $i < 100 && $this->connection->isClientConnectionAlive(); $i++) {
      usleep(10000);
    }
  }

}
