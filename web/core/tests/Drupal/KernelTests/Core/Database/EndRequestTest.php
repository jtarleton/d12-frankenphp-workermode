<?php

declare(strict_types=1);

namespace Drupal\KernelTests\Core\Database;

use Drupal\Core\Database\Database;
use Drupal\Core\Database\SupportsTemporaryTablesInterface;
use Drupal\TestTools\Attribute\ShareEnvironment;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the end of a request in a persistent worker.
 */
#[CoversMethod(Database::class, 'endRequest')]
#[Group('Database')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment(FALSE)]
class EndRequestTest extends DatabaseTestBase {

  /**
   * The query for the number of the connection on the database server.
   */
  private string $id;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->id = match ($this->connection->databaseType()) {
      'mysql' => 'SELECT CONNECTION_ID()',
      'pgsql' => 'SELECT pg_backend_pid()',
      default => $this->markTestSkipped('This database has no server.'),
    };
  }

  /**
   * Tests that the connection object connects again when it is used.
   */
  public function testReconnect(): void {
    $id = $this->connection->query($this->id)->fetchField();
    assert($this->connection instanceof SupportsTemporaryTablesInterface);
    $table = $this->connection->queryTemporary('SELECT [name] FROM {test}');
    Database::endRequest(Database::getAllConnectionInfo());

    $this->assertSame($this->connection, Database::getConnection());
    $this->assertNotSame($id, $this->connection->query($this->id)->fetchField());
    $this->assertSame('4', $this->connection->query('SELECT COUNT(*) FROM {test}')->fetchField());
    $this->expectException(\Exception::class);
    $this->connection->query('SELECT COUNT(*) FROM {' . $table . '}');
  }

  /**
   * Tests that the server has ended the connection in the meantime.
   */
  public function testLostConnection(): void {
    $id = (int) $this->connection->query($this->id)->fetchField();
    $info = Database::getAllConnectionInfo();
    Database::addConnectionInfo('other', 'default', $info['default']['default']);
    $kill = $this->connection->databaseType() === 'mysql' ? "KILL $id" : "SELECT pg_terminate_backend($id)";
    Database::getConnection('default', 'other')->query($kill);
    Database::endRequest($info);
    $this->assertSame('4', $this->connection->query('SELECT COUNT(*) FROM {test}')->fetchField());
  }

  /**
   * Tests that an open transaction is rolled back and forgotten.
   */
  public function testOpenTransaction(): void {
    $called = FALSE;
    $lost = $this->connection->startTransaction();
    $savepoint = $this->connection->startTransaction();
    $this->connection->insert('test')->fields(['name' => 'Lost', 'age' => 1])->execute();
    $this->connection->transactionManager()->addPostTransactionCallback(function () use (&$called): void {
      $called = TRUE;
    });
    Database::endRequest(Database::getAllConnectionInfo());
    $this->assertFalse($this->connection->inTransaction());

    // The end of the lost transaction does not affect the next one.
    $transaction = $this->connection->startTransaction();
    $this->connection->insert('test')->fields(['name' => 'Kept', 'age' => 2])->execute();
    unset($savepoint, $lost);
    $this->assertTrue($this->connection->inTransaction());
    $transaction->commitOrRelease();
    unset($transaction);
    $this->assertFalse($called);
    $names = $this->connection->select('test')->fields('test', ['name'])->condition('name', ['Lost', 'Kept'], 'IN')->execute()->fetchCol();
    $this->assertSame(['Kept'], $names);
  }

  /**
   * Tests that changes to the Database class are undone.
   */
  public function testDatabaseClass(): void {
    $info = Database::getAllConnectionInfo();
    Database::addConnectionInfo('other', 'default', ['prefix' => 'one'] + $info['default']['default']);
    Database::setActiveConnection('other');
    Database::startLog('test', 'default');
    $other = Database::getConnection();
    $this->assertSame('other', $other->getKey());
    Database::endRequest($info);

    $this->assertSame($info, Database::getAllConnectionInfo());
    $this->assertSame($this->connection, Database::getConnection());
    $this->assertNull($this->connection->getLogger());
    Database::addConnectionInfo('other', 'default', ['prefix' => 'two'] + $info['default']['default']);
    $this->assertNotSame($other, Database::getConnection('default', 'other'));
    $this->assertSame('two', Database::getConnection('default', 'other')->getPrefix());
  }

}
