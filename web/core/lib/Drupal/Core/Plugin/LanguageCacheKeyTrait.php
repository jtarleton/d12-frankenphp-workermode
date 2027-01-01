<?php

declare(strict_types=1);

namespace Drupal\Core\Plugin;

/**
 * Keeps the language in the cache key of a plugin manager up to date.
 *
 * These plugin managers cache their definitions by language, and get the
 * language when they are created. When a manager is used for several requests,
 * the language of a later request is only known after it was negotiated.
 */
trait LanguageCacheKeyTrait {

  /**
   * Whether the cache key has the language of an earlier request.
   */
  private bool $cacheKeyIsOutdated = FALSE;

  /**
   * Gets the cache key for the current language.
   */
  abstract protected function createCacheKey(): string;

  /**
   * Updates the cache key before it is used for the first time in a request.
   */
  protected function updateCacheKey(): void {
    if ($this->cacheKeyIsOutdated) {
      $this->cacheKey = $this->createCacheKey();
      $this->cacheKeyIsOutdated = FALSE;
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function getCachedDefinitions() {
    $this->updateCacheKey();
    return parent::getCachedDefinitions();
  }

}
