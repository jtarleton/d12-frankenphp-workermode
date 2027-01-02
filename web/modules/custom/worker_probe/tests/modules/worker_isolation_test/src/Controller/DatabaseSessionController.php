<?php

declare(strict_types=1);

namespace Drupal\worker_isolation_test\Controller;

use Drupal\Core\Database\Database;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Leaves state on the database connection, and reports what is there.
 *
 * @see \Drupal\Tests\worker_probe\Functional\DatabaseSessionTest
 */
final class DatabaseSessionController {

  /**
   * Changes one thing and does not undo it.
   */
  public function leave(string $kind, Request $request): JsonResponse {
    $database = \Drupal::database();
    switch ($kind) {
      case 'setting':
        $database->query("SET SESSION time_zone = '+05:00'");
        break;

      case 'variable':
        $database->query("SET @worker_isolation = 'left by A'");
        break;

      case 'table':
        // This hides the real table, but only on this connection.
        $database->query('CREATE TEMPORARY TABLE {worker_isolation_rows} AS SELECT :marker AS marker', [':marker' => 'left by A']);
        break;

      case 'lock':
        // Locks are not limited to a database, and tests can run in parallel.
        $database->query('SELECT GET_LOCK(:name, 0)', [':name' => $database->getPrefix()])->fetchField();
        break;

      case 'transaction':
        $database->query('SET autocommit = 0');
        $database->insert('worker_isolation_rows')->fields(['marker' => 'not committed', 'failure' => ''])->execute();
        break;

      case 'active':
        $this->addInfo('other', 'other_');
        Database::setActiveConnection('other');
        break;

      case 'target':
        Database::ignoreTarget('default', 'replica');
        break;

      case 'log':
        Database::startLog('worker_isolation');
        $database->query("SELECT 'left by A'")->fetchField();
        break;

      case 'info':
        $this->addInfo('extra', $request->query->getAlnum('prefix'));
        return new JsonResponse(Database::getConnection('default', 'extra')->getPrefix());
    }
    return new JsonResponse('left');
  }

  /**
   * Reports what this request finds.
   */
  public function report(Request $request): JsonResponse {
    $database = \Drupal::database();
    $log = json_encode(Database::getLog('worker_isolation'));
    $report = [
      'setting' => $database->query('SELECT @@session.time_zone')->fetchField(),
      'variable' => $database->query('SELECT @worker_isolation')->fetchField(),
      'table' => $database->query('SELECT marker FROM {worker_isolation_rows}')->fetchCol(),
      'autocommit' => $database->query('SELECT @@session.autocommit')->fetchField(),
      'active' => Database::getConnection()->getKey(),
      'target' => (new \ReflectionProperty(Database::class, 'ignoreTargets'))->getValue(),
      'log' => str_contains($log, 'left by A'),
      'events' => $database->isEventEnabled('Drupal\Core\Database\Event\StatementExecutionStartEvent'),
      'keys' => array_keys(Database::getAllConnectionInfo()),
    ];
    if ($marker = $request->query->get('marker')) {
      $database->insert('worker_isolation_rows')->fields(['marker' => $marker, 'failure' => ''])->execute();
    }
    return new JsonResponse($report);
  }

  /**
   * Adds the same database with another prefix.
   */
  private function addInfo(string $key, string $prefix): void {
    Database::addConnectionInfo($key, 'default', ['prefix' => $prefix] + Database::getConnectionInfo()['default']);
  }

}
