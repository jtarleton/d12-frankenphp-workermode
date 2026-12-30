<?php

declare(strict_types=1);

namespace Drupal\Core\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Keeps "kernel.reset" tags on the service that declared them.
 *
 * When a service is decorated, Symfony moves its tags to the decorator, except
 * for tags that describe the behavior of the class. The reset method belongs to
 * the decorated class: the decorator usually does not have it.
 *
 * This must run after
 * \Symfony\Component\DependencyInjection\Compiler\ResolveInstanceofConditionalsPass,
 * which removes the parameter, and before
 * \Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass, which
 * reads it.
 *
 * @see \Drupal\Core\DependencyInjection\Compiler\RegisterResettableServicesPass
 */
class KeepResetTagsPass implements CompilerPassInterface {

  /**
   * {@inheritdoc}
   */
  public function process(ContainerBuilder $container): void {
    // Setting the parameter replaces the default list of DecoratorServicePass,
    // so repeat that list here.
    $container->setParameter('container.behavior_describing_tags', [
      'proxy',
      'container.do_not_inline',
      'container.service_locator',
      'container.service_subscriber',
      'container.service_subscriber.locator',
      RegisterResettableServicesPass::TAG,
    ]);
  }

}
