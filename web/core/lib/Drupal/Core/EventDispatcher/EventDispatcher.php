<?php

declare(strict_types=1);

namespace Drupal\Core\EventDispatcher;

use Symfony\Component\EventDispatcher\EventDispatcher as SymfonyEventDispatcher;

/**
 * Removes listeners added at runtime when it is reset.
 *
 * The container registers event subscribers when it creates this service and
 * then calls ::lockRegistrations(). Listeners added after that, for example
 * while a request is handled, are removed by ::reset(). A kernel that handles
 * several requests resets this service between them, so that such listeners
 * only apply to the request that added them.
 *
 * This does not implement \Symfony\Contracts\Service\ResetInterface, because
 * Symfony copies the definition of a service that it configures by interface.
 * Objects that were added to the definition as a subscriber would be copies.
 */
class EventDispatcher extends SymfonyEventDispatcher {

  /**
   * Whether the container has finished registering listeners.
   */
  private bool $locked = FALSE;

  /**
   * Listeners added after registration was locked, with their event names.
   *
   * @var list<array{string, callable|array}>
   */
  private array $runtimeListeners = [];

  /**
   * Marks the end of the listener registrations from the container.
   */
  public function lockRegistrations(): void {
    $this->locked = TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function addListener(string $eventName, callable|array $listener, int $priority = 0): void {
    parent::addListener($eventName, $listener, $priority);
    if ($this->locked) {
      $this->runtimeListeners[] = [$eventName, $listener];
    }
  }

  /**
   * Removes the listeners added after registration was locked.
   */
  public function reset(): void {
    foreach ($this->runtimeListeners as [$event_name, $listener]) {
      $this->removeListener($event_name, $listener);
    }
    $this->runtimeListeners = [];
  }

}
