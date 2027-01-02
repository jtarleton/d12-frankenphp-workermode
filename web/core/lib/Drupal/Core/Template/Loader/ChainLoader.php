<?php

declare(strict_types=1);

namespace Drupal\Core\Template\Loader;

use Symfony\Contracts\Service\ResetInterface;
use Twig\Loader\ChainLoader as TwigChainLoader;
use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * Loads templates from other loaders.
 *
 * Twig's own class remembers whether a template exists. That depends on the
 * theme, which can differ between the requests that one process handles.
 */
class ChainLoader implements LoaderInterface, ResetInterface {

  /**
   * The loaders, in the order in which they are tried.
   *
   * @var \Twig\Loader\LoaderInterface[]
   */
  private array $loaders = [];

  /**
   * Twig's own chain of the same loaders.
   */
  private TwigChainLoader $chain;

  public function __construct() {
    $this->reset();
  }

  /**
   * Adds a loader.
   */
  public function addLoader(LoaderInterface $loader): void {
    $this->loaders[] = $loader;
    $this->chain->addLoader($loader);
  }

  /**
   * Gets the loaders.
   *
   * @return \Twig\Loader\LoaderInterface[]
   *   The loaders.
   */
  public function getLoaders(): array {
    return $this->loaders;
  }

  /**
   * {@inheritdoc}
   */
  public function getSourceContext(string $name): Source {
    return $this->chain->getSourceContext($name);
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheKey(string $name): string {
    return $this->chain->getCacheKey($name);
  }

  /**
   * {@inheritdoc}
   */
  public function isFresh(string $name, int $time): bool {
    return $this->chain->isFresh($name, $time);
  }

  /**
   * {@inheritdoc}
   */
  public function exists(string $name): bool {
    return $this->chain->exists($name);
  }

  /**
   * {@inheritdoc}
   */
  public function reset(): void {
    $this->chain = new TwigChainLoader($this->loaders);
  }

}
