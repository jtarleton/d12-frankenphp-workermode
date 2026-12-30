<?php

declare(strict_types=1);

namespace Drupal\Core\Session;

use Symfony\Component\HttpFoundation\Session\Storage\Proxy\SessionHandlerProxy;

/**
 * Forwards PHP session callbacks without retaining the request's storage.
 *
 * @internal
 *   The session storage must own the delegate until session saving completes.
 */
final class WeakSessionHandler implements \SessionHandlerInterface, \SessionUpdateTimestampHandlerInterface, \SessionIdInterface {

  /**
   * The delegate owned by the session storage.
   *
   * @var \WeakReference<\Symfony\Component\HttpFoundation\Session\Storage\Proxy\SessionHandlerProxy>
   */
  private readonly \WeakReference $handler;

  /**
   * Constructs a weak session callback adapter.
   */
  public function __construct(SessionHandlerProxy $handler) {
    $this->handler = \WeakReference::create($handler);
  }

  /**
   * Gets the live delegate, rejecting callbacks after storage disposal.
   */
  private function getHandler(): SessionHandlerProxy {
    return $this->handler->get() ?? throw new \LogicException('Session storage was released before session callbacks completed.');
  }

  /**
   * {@inheritdoc}
   */
  public function open(string $path, string $name): bool {
    return $this->getHandler()->open($path, $name);
  }

  /**
   * {@inheritdoc}
   */
  public function close(): bool {
    return $this->getHandler()->close();
  }

  /**
   * {@inheritdoc}
   */
  public function read(#[\SensitiveParameter] string $id): string|false {
    return $this->getHandler()->read($id);
  }

  /**
   * {@inheritdoc}
   */
  public function write(#[\SensitiveParameter] string $id, string $data): bool {
    return $this->getHandler()->write($id, $data);
  }

  /**
   * {@inheritdoc}
   */
  public function destroy(#[\SensitiveParameter] string $id): bool {
    return $this->getHandler()->destroy($id);
  }

  /**
   * {@inheritdoc}
   */
  public function gc(int $max_lifetime): int|false {
    return $this->getHandler()->gc($max_lifetime);
  }

  /**
   * {@inheritdoc}
   */
  public function create_sid(): string {
    return $this->getHandler()->create_sid();
  }

  /**
   * {@inheritdoc}
   */
  public function validateId(#[\SensitiveParameter] string $id): bool {
    return $this->getHandler()->validateId($id);
  }

  /**
   * {@inheritdoc}
   */
  public function updateTimestamp(#[\SensitiveParameter] string $id, string $data): bool {
    return $this->getHandler()->updateTimestamp($id, $data);
  }

}
