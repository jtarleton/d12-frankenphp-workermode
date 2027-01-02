<?php

declare(strict_types=1);

namespace Drupal\Core\Database;

/**
 * Holds the client connection of a database connection.
 *
 * This is a separate file, because the coding standard does not support
 * property hooks yet.
 *
 * phpcs:ignoreFile
 *
 * @internal
 */
trait ClientConnectionTrait {

  /**
   * The actual client connection.
   *
   * After Connection::closeClientConnection(), reading this opens a new one.
   *
   * @var object|null
   */
  protected $connection {
    get {
      if ($this->isClientConnectionClosed) {
        $this->connection = Database::openClientConnection($this->key, $this->target);
        $this->isClientConnectionClosed = FALSE;
      }
      return $this->connection;
    }
  }

  /**
   * Whether the client connection was closed, to be opened again when needed.
   */
  private bool $isClientConnectionClosed = FALSE;

}
