<?php

namespace Drupal\Core\Entity;

use Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException;
use Drupal\Component\Plugin\Exception\PluginNotFoundException;
use Drupal\Component\Plugin\PluginBase;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\DependencyInjection\ClassResolverInterface;
use Drupal\Core\Entity\Exception\InvalidLinkTemplateException;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\Core\Entity\Attribute\EntityType;
use Drupal\Core\Plugin\Discovery\AttributeDiscoveryWithAnnotations;
use Drupal\Core\StringTranslation\TranslationInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Manages entity type plugin definitions.
 *
 * Each entity type definition array is set in the entity type's annotation and
 * altered by hook_entity_type_alter().
 *
 * Do not use hook_entity_type_alter() hook to add information to entity types,
 * unless one of the following is true:
 * - You are filling in default values.
 * - You need to dynamically add information only in certain circumstances.
 * - Your hook needs to run after hook_entity_type_build() implementations.
 * Use hook_entity_type_build() instead in all other cases.
 *
 * @see \Drupal\Core\Entity\Annotation\EntityType
 * @see \Drupal\Core\Entity\EntityInterface
 * @see \Drupal\Core\Entity\EntityTypeInterface
 * @see hook_entity_type_alter()
 * @see hook_entity_type_build()
 */
class EntityTypeManager extends DefaultPluginManager implements EntityTypeManagerInterface, ResetInterface {

  /**
   * Contains instantiated handlers keyed by handler type and entity type.
   *
   * @var array
   */
  protected $handlers = [];

  /**
   * The string translation service.
   *
   * NULL when the service is fetched through a service closure; use
   * ::getStringTranslation().
   *
   * @var \Drupal\Core\StringTranslation\TranslationInterface|null
   */
  protected $stringTranslation;

  /**
   * Fetches the string translation service, if it is not held directly.
   */
  private ?\Closure $stringTranslationClosure = NULL;

  /**
   * The entity last installed schema repository.
   *
   * NULL when the service is fetched through a service closure; use
   * ::getEntityLastInstalledSchemaRepository().
   *
   * @var \Drupal\Core\Entity\EntityLastInstalledSchemaRepositoryInterface|null
   */
  protected $entityLastInstalledSchemaRepository;

  /**
   * Fetches the last installed schema repository, if it is not held directly.
   */
  private ?\Closure $entityLastInstalledSchemaRepositoryClosure = NULL;

  /**
   * The checksum of the definition cache tags at the last reset.
   */
  private ?string $definitionsChecksum = NULL;

  /**
   * Constructs a new Entity plugin manager.
   *
   * @param \Traversable $namespaces
   *   An object that implements \Traversable which contains the root paths
   *   keyed by the corresponding namespace to look for plugin implementations.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The cache backend to use.
   * @param \Drupal\Core\StringTranslation\TranslationInterface|\Closure $stringTranslation
   *   The string translation, or a service closure that returns it.
   * @param \Drupal\Core\DependencyInjection\ClassResolverInterface $classResolver
   *   The class resolver.
   * @param \Drupal\Core\Entity\EntityLastInstalledSchemaRepositoryInterface|\Closure $entityLastInstalledSchemaRepository
   *   The entity last installed schema repository, or a service closure that
   *   returns it.
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   */
  public function __construct(
    \Traversable $namespaces,
    ModuleHandlerInterface $module_handler,
    CacheBackendInterface $cache,
    TranslationInterface|\Closure $stringTranslation,
    protected ClassResolverInterface $classResolver,
    EntityLastInstalledSchemaRepositoryInterface|\Closure $entityLastInstalledSchemaRepository,
    protected ContainerInterface $container,
  ) {
    parent::__construct('Entity', $namespaces, $module_handler, EntityInterface::class);

    $this->setCacheBackend($cache, 'entity_type', ['entity_types']);
    $this->alterInfo('entity_type');

    $this->discovery = new AttributeDiscoveryWithAnnotations($this->subdir, $this->namespaces, EntityType::class, 'Drupal\Core\Entity\Annotation\EntityType');
    // Service closures let a persistent worker reuse this manager across
    // requests without holding request-scoped services.
    if ($stringTranslation instanceof \Closure) {
      $this->stringTranslationClosure = $stringTranslation;
    }
    else {
      $this->stringTranslation = $stringTranslation;
    }
    if ($entityLastInstalledSchemaRepository instanceof \Closure) {
      $this->entityLastInstalledSchemaRepositoryClosure = $entityLastInstalledSchemaRepository;
    }
    else {
      $this->entityLastInstalledSchemaRepository = $entityLastInstalledSchemaRepository;
    }
  }

  /**
   * Prepares the manager for reuse by another request.
   *
   * Persistent workers call this between requests. Handlers are dropped,
   * because they hold request-scoped services and loaded entities. Definitions
   * are kept unless their cache tags were invalidated, including by another
   * process.
   */
  public function reset(): void {
    $this->handlers = [];
    $checksum = (string) $this->container->get('cache_tags.invalidator.checksum')->getCurrentChecksum($this->cacheTags);
    if ($checksum !== $this->definitionsChecksum) {
      $this->definitions = NULL;
      $this->definitionsChecksum = $checksum;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function resetRequestState(): void {
    // ::reset() only drops the definitions if they changed.
  }

  /**
   * Gets the string translation service.
   *
   * @return \Drupal\Core\StringTranslation\TranslationInterface
   *   The string translation service.
   */
  protected function getStringTranslation(): TranslationInterface {
    return $this->stringTranslationClosure ? ($this->stringTranslationClosure)() : $this->stringTranslation;
  }

  /**
   * Gets the entity last installed schema repository.
   *
   * @return \Drupal\Core\Entity\EntityLastInstalledSchemaRepositoryInterface
   *   The entity last installed schema repository.
   */
  protected function getEntityLastInstalledSchemaRepository(): EntityLastInstalledSchemaRepositoryInterface {
    return $this->entityLastInstalledSchemaRepositoryClosure ? ($this->entityLastInstalledSchemaRepositoryClosure)() : $this->entityLastInstalledSchemaRepository;
  }

  /**
   * {@inheritdoc}
   */
  public function processDefinition(&$definition, $plugin_id) {
    /** @var \Drupal\Core\Entity\EntityTypeInterface $definition */
    parent::processDefinition($definition, $plugin_id);

    // All link templates must have a leading slash.
    foreach ((array) $definition->getLinkTemplates() as $link_relation_name => $link_template) {
      if ($link_template[0] != '/') {
        throw new InvalidLinkTemplateException("Link template '$link_relation_name' for entity type '$plugin_id' must start with a leading slash, the current link template is '$link_template'");
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function findDefinitions() {
    $definitions = $this->getDiscovery()->getDefinitions();
    $bundle_class_bundle_info = [];
    $definitions = array_filter($definitions, function (EntityTypeInterface $definition, string $id) use (&$bundle_class_bundle_info) {
      // Derivatives are bundle class definitions and not actual entity types.
      if (str_contains($id, PluginBase::DERIVATIVE_SEPARATOR)) {
        $bundle_info = $definition->get('entity_type_bundle_info');
        if ($bundle_info !== NULL) {
          // Normalize the class string.
          $this->processDefinition($definition, $id);
          [$entity_type_id, $bundle] = explode(PluginBase::DERIVATIVE_SEPARATOR, $id);
          $bundle_class_bundle_info[$entity_type_id][$bundle] = [
            'class' => $definition->getClass(),
            'label' => $definition->getLabel(),
            'translatable' => $bundle_info[$bundle]['translatable'],
          ];
        }
        return FALSE;
      }

      return TRUE;
    }, ARRAY_FILTER_USE_BOTH);
    $this->moduleHandler->invokeAllWith('entity_type_build', function (callable $hook, string $module) use (&$definitions) {
      $hook($definitions);
    });
    foreach ($definitions as $plugin_id => $definition) {
      $this->processDefinition($definition, $plugin_id);
    }
    foreach ($bundle_class_bundle_info as $entity_type_id => $bundle_data) {
      if (!isset($definitions[$entity_type_id])) {
        continue;
      }
      $entity_type_bundle_info = $definitions[$entity_type_id]->get('entity_type_bundle_info') ?? [];
      $entity_type_bundle_info += $bundle_data;
      $definitions[$entity_type_id]->set('entity_type_bundle_info', $entity_type_bundle_info);
    }
    $this->alterDefinitions($definitions);

    return $definitions;
  }

  /**
   * {@inheritdoc}
   */
  public function getDefinition($entity_type_id, $exception_on_invalid = TRUE) {
    if (str_contains($entity_type_id, PluginBase::DERIVATIVE_SEPARATOR)) {
      throw new \LogicException('Bundle entity types are not supported directly.');
    }
    if (($entity_type = parent::getDefinition($entity_type_id, FALSE)) && class_exists($entity_type->getClass())) {
      return $entity_type;
    }
    elseif (!$exception_on_invalid) {
      return NULL;
    }

    throw new PluginNotFoundException($entity_type_id, sprintf('The "%s" entity type does not exist.', $entity_type_id));
  }

  /**
   * Gets the active definition for a content entity type.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   *
   * @return \Drupal\Core\Entity\EntityTypeInterface
   *   The active entity type definition.
   *
   * @internal
   */
  public function getActiveDefinition($entity_type_id) {
    $definition = $this->getEntityLastInstalledSchemaRepository()->getLastInstalledDefinition($entity_type_id);
    return $definition ?: $this->getDefinition($entity_type_id);
  }

  /**
   * {@inheritdoc}
   */
  public function clearCachedDefinitions() {
    parent::clearCachedDefinitions();
    $this->handlers = [];
  }

  /**
   * {@inheritdoc}
   */
  public function useCaches($use_caches = FALSE) {
    parent::useCaches($use_caches);
    if (!$use_caches) {
      $this->handlers = [];
      $this->container->get('entity.memory_cache')->reset();
    }
  }

  /**
   * {@inheritdoc}
   */
  public function hasHandler($entity_type_id, $handler_type) {
    if ($definition = $this->getDefinition($entity_type_id, FALSE)) {
      return $definition->hasHandlerClass($handler_type);
    }

    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function getStorage($entity_type_id) {
    return $this->getHandler($entity_type_id, 'storage');
  }

  /**
   * {@inheritdoc}
   */
  public function getListBuilder($entity_type_id) {
    return $this->getHandler($entity_type_id, 'list_builder');
  }

  /**
   * {@inheritdoc}
   */
  public function getFormObject($entity_type_id, $operation) {
    if (!$class = $this->getDefinition($entity_type_id, TRUE)->getFormClass($operation)) {
      $handlers = $this->getDefinition($entity_type_id, TRUE)->getHandlerClasses();
      if (!isset($handlers['form'][$operation])) {
        throw new InvalidPluginDefinitionException($entity_type_id, sprintf('The "%s" entity type did not specify a "%s" form class.', $entity_type_id, $operation));
      }
      throw new InvalidPluginDefinitionException($entity_type_id, sprintf('The "%s" form handler of the "%s" entity type specifies a non-existent class "%s".', $operation, $entity_type_id, $handlers['form'][$operation]));
    }

    $form_object = $this->classResolver->getInstanceFromDefinition($class);
    if (!$form_object instanceof EntityFormInterface) {
      throw new InvalidPluginDefinitionException($entity_type_id, sprintf('The "%s" form handler of the "%s" entity type specifies a class "%s" that does not extend "%s".', $operation, $entity_type_id, $class, EntityFormInterface::class));
    }

    return $form_object
      ->setStringTranslation($this->getStringTranslation())
      ->setModuleHandler($this->moduleHandler)
      ->setEntityTypeManager($this)
      ->setOperation($operation);
  }

  /**
   * {@inheritdoc}
   */
  public function getRouteProviders($entity_type_id) {
    if (!isset($this->handlers['route_provider'][$entity_type_id])) {
      $route_provider_classes = $this->getDefinition($entity_type_id, TRUE)->getRouteProviderClasses();

      foreach ($route_provider_classes as $type => $class) {
        $this->handlers['route_provider'][$entity_type_id][$type] = $this->createHandlerInstance($class, $this->getDefinition($entity_type_id));
      }
    }

    return $this->handlers['route_provider'][$entity_type_id] ?? [];
  }

  /**
   * {@inheritdoc}
   */
  public function getViewBuilder($entity_type_id) {
    return $this->getHandler($entity_type_id, 'view_builder');
  }

  /**
   * {@inheritdoc}
   */
  public function getAccessControlHandler($entity_type_id) {
    return $this->getHandler($entity_type_id, 'access');
  }

  /**
   * {@inheritdoc}
   */
  public function getHandler($entity_type_id, $handler_type) {
    if (!isset($this->handlers[$handler_type][$entity_type_id])) {
      $definition = $this->getDefinition($entity_type_id);
      $class = $definition->getHandlerClass($handler_type);
      if (!$class) {
        $handlers = $definition->getHandlerClasses();
        if (!isset($handlers[$handler_type])) {
          throw new InvalidPluginDefinitionException($entity_type_id, sprintf('The "%s" entity type did not specify a %s handler.', $entity_type_id, $handler_type));
        }
        throw new InvalidPluginDefinitionException($entity_type_id, sprintf('The %s handler of the "%s" entity type specifies a non-existent class "%s".', $handler_type, $entity_type_id, $handlers[$handler_type]));
      }
      $this->handlers[$handler_type][$entity_type_id] = $this->createHandlerInstance($class, $definition);
    }

    return $this->handlers[$handler_type][$entity_type_id];
  }

  /**
   * {@inheritdoc}
   */
  public function createHandlerInstance($class, ?EntityTypeInterface $definition = NULL) {
    if (is_subclass_of($class, 'Drupal\Core\Entity\EntityHandlerInterface')) {
      $handler = $class::createInstance($this->container, $definition);
    }
    else {
      $handler = new $class($definition);
    }
    if (method_exists($handler, 'setModuleHandler')) {
      $handler->setModuleHandler($this->moduleHandler);
    }
    if (method_exists($handler, 'setStringTranslation')) {
      $handler->setStringTranslation($this->getStringTranslation());
    }

    return $handler;
  }

}
