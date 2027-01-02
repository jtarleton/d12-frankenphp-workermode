<?php

declare(strict_types=1);

namespace Drupal\Core\DependencyInjection\Compiler;

use Drupal\Core\Cache\CacheCollectorInterface;
use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\Core\Utility\FileParsingCacheCollectorBase;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

/**
 * Adds services to the "kernel.resettable_services" container parameter.
 *
 * Services are collected by the "kernel.reset" tag, which has these attributes:
 * - method: The method to call, without arguments. Required.
 * - on_invalid: (optional) Set to "ignore" to skip the call if the service does
 *   not have the method, for services whose class depends on the site.
 * - priority: (optional) Services with a higher priority are reset first.
 *   Defaults to 0. Services with the same priority are reset in the order in
 *   which they are defined.
 *
 * A service can have several tags to call several methods. The first priority
 * that is set applies to the service.
 *
 * The tag and its "method" and "on_invalid" attributes are the same as in
 * Symfony, so that services of Symfony components and bundles work unchanged.
 * Symfony's own pass is not used because it depends on references to services
 * that are already initialized, which Drupal's container does not support, and
 * because it does not support priorities.
 *
 * @see \Drupal\Core\DrupalKernel::handle()
 * @see \Symfony\Component\DependencyInjection\Compiler\ResettableServicePass
 */
class RegisterResettableServicesPass implements CompilerPassInterface {

  /**
   * The name of the service tag.
   */
  public const string TAG = 'kernel.reset';

  /**
   * {@inheritdoc}
   */
  public function process(ContainerBuilder $container): void {
    $container->getParameterBag()->remove('container.behavior_describing_tags');

    $methods = $priorities = [];
    $this->tagCachedServices($container);
    foreach ($container->findTaggedServiceIds(self::TAG, TRUE) as $id => $tags) {
      $definition = $container->getDefinition($id);
      if (!$definition->isShared()) {
        // The container does not keep track of instances that are not shared.
        $container->log($this, sprintf('Ignored the "%s" tag of service "%s" because the service is not shared.', self::TAG, $id));
        continue;
      }
      foreach ($tags as $attributes) {
        if (!isset($attributes['method'])) {
          throw new InvalidArgumentException(sprintf('The "%s" tag of service "%s" requires the "method" attribute.', self::TAG, $id));
        }
        $methods[$id][$attributes['method']] = ($attributes['on_invalid'] ?? NULL) === 'ignore';
        $priorities[$id] ??= $attributes['priority'] ?? NULL;
      }
      // The kernel looks up initialized services by ID, which is not possible
      // for private services.
      $definition->setPublic(TRUE);
    }
    // Sorting is stable, so services with the same priority keep their order.
    uksort($methods, static fn (string $a, string $b): int => ($priorities[$b] ?? 0) <=> ($priorities[$a] ?? 0));

    $container->setParameter('kernel.resettable_services', $methods);
  }

  /**
   * Adds the tag to plugin managers, cache collectors and memory caches.
   *
   * The first two keep a copy of something in a shared cache, which another
   * process can change. A memory cache replaces a property, so it can also hold
   * what one user has access to. This does not use autoconfiguration, because
   * not all modules enable it, and a module can not know that its service needs
   * this.
   */
  private function tagCachedServices(ContainerBuilder $container): void {
    foreach ($container->getDefinitions() as $definition) {
      $class = $container->getParameterBag()->resolveValue($definition->getClass());
      // A proxy creates the original service, which has a definition as well.
      if (!$class || $definition->isAbstract() || $definition->isSynthetic() || !$definition->isShared() || str_contains($class, '\\ProxyClass\\')) {
        continue;
      }
      $reflection = $container->getReflectionClass($class, FALSE);
      if ($reflection?->isSubclassOf(DefaultPluginManager::class)) {
        $definition->addTag(self::TAG, ['method' => 'resetRequestState']);
      }
      elseif ($reflection?->implementsInterface(MemoryCacheInterface::class) && $reflection->hasMethod('reset') && !$definition->hasTag(self::TAG)) {
        $definition->addTag(self::TAG, ['method' => 'reset']);
      }
      // Parsed files are compared by their modification time.
      elseif ($reflection?->implementsInterface(CacheCollectorInterface::class) && !$reflection->isSubclassOf(FileParsingCacheCollectorBase::class)) {
        $definition->addTag(self::TAG, ['method' => $reflection->hasMethod('resetRequestState') ? 'resetRequestState' : 'reset']);
      }
    }
  }

}
