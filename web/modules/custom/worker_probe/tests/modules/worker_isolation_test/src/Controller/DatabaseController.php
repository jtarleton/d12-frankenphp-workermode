<?php

declare(strict_types=1);

namespace Drupal\worker_isolation_test\Controller;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Writes rows, and loses the connection to the database on purpose.
 *
 * @see web/modules/custom/worker_probe/tests/modules/worker_isolation_test/database-proxy.php
 */
final class DatabaseController {

  /**
   * Writes rows in the way that the kind of failure needs.
   */
  public function write(string $kind, Request $request): JsonResponse {
    $database = \Drupal::database();
    $marker = $request->query->getAlnum('marker');
    $failure = \Drupal::state()->get('worker_isolation_test.fault') === 'retry';
    switch ($kind) {
      case 'plain':
        $this->insert($database, $marker);
        break;

      // These names differ from the text that the proxy looks for, because
      // Drupal also puts the path in queries.
      case 'query':
      case 'reply':
        // The control does what a database layer with a naive retry does.
        try {
          $this->insert($database, $marker, "lose-$kind");
        }
        catch (\Exception $e) {
          if (!$failure) {
            throw $e;
          }
          $key = 'retry';
          Database::addConnectionInfo($key, 'default', Database::getConnectionInfo()['default']);
          $database = Database::getConnection('default', $key);
          $this->insert($database, $marker);
        }
        break;

      case 'transaction':
        $transaction = $database->startTransaction();
        $this->insert($database, $marker . 'outer');
        $savepoint = $database->startTransaction();
        $this->insert($database, $marker . 'inner');
        $this->insert($database, $marker . 'lost', 'lose-query');
        $savepoint->commitOrRelease();
        $transaction->commitOrRelease();
        break;

      case 'caught':
        // Code that catches the error must not write outside the transaction.
        $transaction = $database->startTransaction();
        $this->insert($database, $marker . 'before');
        try {
          $this->insert($database, $marker . 'lost', 'lose-query');
        }
        catch (\Exception) {
        }
        $this->insert($database, $marker . 'after');
        $transaction->commitOrRelease();
        break;

      case 'commit':
        $transaction = $database->startTransaction();
        $this->insert($database, $marker, 'lose-commit');
        $transaction->commitOrRelease();
        break;
    }
    return new JsonResponse(['uid' => (int) \Drupal::currentUser()->id(), 'connection' => $this->connection($database)]);
  }

  /**
   * Reports the connection and whether a transaction is open.
   */
  public function report(): JsonResponse {
    $database = \Drupal::database();
    return new JsonResponse([
      'uid' => (int) \Drupal::currentUser()->id(),
      'connection' => $this->connection($database),
      'transaction' => $database->inTransaction(),
    ]);
  }

  /**
   * Inserts a row.
   */
  private function insert(Connection $database, string $marker, string $failure = ''): void {
    $database->insert('worker_isolation_rows')->fields(['marker' => $marker, 'failure' => $failure])->execute();
  }

  /**
   * Gets the number that the server gave to the connection.
   */
  private function connection(Connection $database): int {
    return (int) $database->query('SELECT CONNECTION_ID()')->fetchField();
  }

}
