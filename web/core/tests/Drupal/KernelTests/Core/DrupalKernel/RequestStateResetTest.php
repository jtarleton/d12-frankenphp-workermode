<?php

declare(strict_types=1);

namespace Drupal\KernelTests\Core\DrupalKernel;

use Drupal\Core\Cache\Cache;
use Drupal\Core\DrupalKernel;
use Drupal\Core\Language\Language;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\Core\Session\UserSession;
use Drupal\file\FileReferenceResolver;
use Drupal\KernelTests\KernelTestBase;
use Drupal\system\Entity\Menu;
use Drupal\TestTools\Attribute\ShareEnvironment;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Tests that services forget what belongs to one request.
 */
#[CoversMethod(DrupalKernel::class, 'resetServices')]
#[Group('DrupalKernel')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment(FALSE)]
class RequestStateResetTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'comment',
    'config_translation',
    'editor',
    'field',
    'file',
    'filter',
    'language',
    'layout_builder',
    'layout_discovery',
    'link',
    'locale',
    'media',
    'menu_link_content',
    'node',
    'path_alias',
    'system',
    'update',
    'user',
    'views',
    'workspaces',
  ];

  /**
   * Tests that services forget what belongs to one request.
   */
  public function testRequestState(): void {
    $french = new Language(['id' => 'fr']);
    $user = new UserSession(['uid' => 2]);
    // The values that an earlier request leaves behind, by service.
    $properties = [
      'account_switcher' => ['accountStack' => [$user], 'originalSessionSaving' => TRUE],
      'comment.manager' => ['authenticatedCanPostComments' => TRUE],
      'context.repository' => ['contexts' => ['old']],
      'entity_display.repository' => ['displayModeInfo' => ['old']],
      'entity.last_installed_schema.repository' => [
        'entityTypeDefinitions' => ['old'],
        'entityFieldStorageDefinitions' => ['old'],
      ],
      'entity_field.manager' => [
        'baseFieldDefinitions' => ['old'],
        'fieldDefinitions' => ['old'],
        'fieldStorageDefinitions' => ['old'],
        'activeFieldStorageDefinitions' => ['old'],
        'extraFields' => ['old'],
        'fieldMap' => ['old'],
        'fieldMapByFieldType' => ['old'],
      ],
      'entity_type.bundle.info' => ['bundleInfo' => ['old']],
      'Drupal\Core\Queue\InstantQueueRunnerInterface' => ['queues' => ['old']],
      'language.config_factory_override' => ['language' => $french],
      'language_manager' => [
        'languages' => ['old'],
        'negotiatedLanguages' => ['old' => $french],
        'negotiatedMethods' => ['old'],
        'initialized' => TRUE,
        'initializing' => ['old' => TRUE],
      ],
      'language_negotiator' => [
        'currentUser' => $user,
        'negotiatedLanguages' => ['old' => $french],
        'methods' => ['old'],
      ],
      'layout_builder.tempstore_repository' => ['cache' => ['old']],
      'lock.persistent' => ['locks' => ['old' => TRUE]],
      'locale.plural.formula' => ['formulae' => ['old']],
      'locale.config_manager' => ['translations' => ['old']],
      'exception.final' => ['errorLevel' => 'old'],
      FileReferenceResolver::class => ['fileFields' => ['old'], 'fieldColumns' => ['old']],
      'image.factory' => ['toolkitId' => 'old'],
      'library.discovery' => ['cid' => 'old', 'storage' => ['old']],
      'drupal.proxy_original_service.menu.active_trail' => ['cid' => 'old', 'storage' => ['old'], 'tags' => ['old']],
      'menu_link.static.overrides' => ['config' => 'old'],
      'module_handler' => ['hookImplementationLists' => ['old']],
      'page_cache_kill_switch' => ['kill' => TRUE],
      'pager.manager' => ['pagers' => ['old'], 'maxPagerElementId' => 3],
      'Drupal\path_alias\AliasPathMatcher.inner' => ['frontPage' => 'old', 'regexes' => ['old']],
      'path_alias.manager' => [
        'lookupMap' => ['old'],
        'noPath' => ['old'],
        'noAlias' => ['old'],
        'requestedPaths' => ['old'],
      ],
      'config.manager' => ['configCollectionInfo' => 'old'],
      'config.storage' => ['findByPrefixCache' => ['old']],
      'country_manager' => ['countries' => ['old']],
      'datetime.time' => ['proxyRequestTime' => 1.0],
      'media.oembed.url_resolver' => ['urlCache' => ['old']],
      'node.view_all_nodes_memory_cache' => ['cache' => ['old']],
      'views.views_data_helper' => ['fields' => ['old']],
      'date.formatter' => ['dateFormats' => ['old']],
      'element_info' => ['elementInfo' => ['old']],
      'path_alias.prefix_list' => ['storage' => ['old']],
      'plugin.manager.field.formatter' => ['formatterOptions' => ['old']],
      'plugin.manager.field.widget' => ['widgetOptions' => ['old']],
      'plugin.manager.mail' => ['instances' => ['old']],
      'plugin.manager.config_translation.mapper' => ['definitions' => ['old']],
      'plugin.manager.editor' => ['editors' => ['old'], 'attachments' => ['old']],
      'plugin.manager.menu.contextual_link' => ['definitions' => ['old'], 'pluginsByGroup' => ['old']],
      'plugin.manager.menu.local_action' => ['definitions' => ['old'], 'instances' => ['old']],
      'plugin.manager.menu.local_task' => [
        'definitions' => ['old'],
        'instances' => ['old'],
        'taskData' => ['old'],
        'loadingLocalTasks' => TRUE,
      ],
      'redirect.destination' => ['destination' => 'old'],
      'redirect_response_subscriber' => ['ignoreDestination' => TRUE],
      'render_cache' => ['placeholderResultsCache' => ['old']],
      'router.no_access_checks' => ['allow' => ['old']],
      // Kernel tests keep the real service with this ID.
      'test.router.route_provider' => ['routes' => ['old'], 'extraCacheKeyParts' => ['workspace' => 'old']],
      'session_handler.write_safe' => ['sessionWritable' => FALSE],
      'state' => ['keysSetDuringRequest' => ['old'], 'storage' => ['old']],
      'string_translation' => ['defaultLangcode' => 'fr'],
      'theme.registry' => [
        'registry' => ['old'],
        'runtimeRegistry' => ['old'],
        'preprocessForSuggestions' => ['old'],
        'themeHookList' => ['old'],
      ],
      'twig' => ['templateClasses' => ['old']],
      'twig.loader.theme_registry' => ['cache' => ['old'], 'errorCache' => ['old']],
      'update.manager' => ['projects' => ['old']],
      'update.processor' => ['fetchTasks' => ['old'], 'failed' => ['old']],
      'views.route_subscriber' => ['viewsDisplayPairs' => ['old']],
      'views.views_data' => [
        'langcode' => 'old',
        'storage' => ['old'],
        'allStorage' => ['old'],
        'fullyLoaded' => TRUE,
        'loading' => TRUE,
      ],
      'variation_cache.access_policy' => ['redirectChainCache' => ['old']],
      'variation_cache.access_policy_memory' => ['redirectChainCache' => ['old']],
      'workspaces.manager' => ['activeWorkspace' => FALSE],
      'workspaces.repository' => ['tree' => ['old']],
      'workspaces.tracker' => ['associatedRevisions' => ['old'], 'associatedInitialRevisions' => ['old']],
    ];
    $this->container->get('router.no_access_checks')->setContext($this->container->get('router.request_context'));
    $access = function (string $id, string $property, mixed $value = NULL, bool $write = FALSE): mixed {
      $service = $this->container->get($id);
      $property = new \ReflectionProperty($service, $property);
      if ($write) {
        $property->setValue($service, $value);
      }
      return $property->getValue($service);
    };
    // Creating a service can change others, so create all of them first.
    array_map($this->container->get(...), array_keys($properties));
    foreach ($properties as $id => $values) {
      foreach ($values as $property => $value) {
        $access($id, $property, $value, TRUE);
      }
    }

    $kernel = $this->container->get('kernel');
    (new \ReflectionMethod($kernel, 'resetServices'))->invoke($kernel);

    $kept = [];
    foreach ($properties as $id => $values) {
      foreach ($values as $property => $value) {
        if ($access($id, $property) === $value) {
          $kept[] = "$id::$property";
        }
      }
    }
    $this->assertSame([], $kept);
  }

  /**
   * Tests that all plugin managers forget their definitions.
   */
  public function testPluginManagers(): void {
    $managers = [];
    assert($this->container instanceof Container);
    foreach ($this->container->getServiceIds() as $id) {
      if (str_contains(strtolower($id), 'plugin') && ($manager = $this->container->get($id, ContainerInterface::NULL_ON_INVALID_REFERENCE)) instanceof DefaultPluginManager) {
        $managers[$id] = $manager;
      }
    }
    // Entity types are compared by the checksum of their cache tags.
    Cache::invalidateTags(['entity_types']);
    $this->assertGreaterThan(40, count($managers));
    $definitions = new \ReflectionProperty(DefaultPluginManager::class, 'definitions');
    foreach ($managers as $manager) {
      $definitions->setValue($manager, ['old' => []]);
    }

    $kernel = $this->container->get('kernel');
    (new \ReflectionMethod($kernel, 'resetServices'))->invoke($kernel);

    $this->assertSame([], array_keys(array_filter($managers, static fn (DefaultPluginManager $manager): bool => $definitions->getValue($manager) !== NULL)));
  }

  /**
   * Tests a change that another process makes.
   */
  public function testChangeByOtherProcess(): void {
    $this->installEntitySchema('menu_link_content');
    $manager = $this->container->get('plugin.manager.block');
    $typed_data = $this->container->get('typed_data_manager');
    $this->assertFalse($manager->hasDefinition('system_menu_block:test'));
    // Another process does not have the objects of this one.
    $other = clone $manager;
    $this->container->set('plugin.manager.block', $other);
    Menu::create(['id' => 'test', 'label' => 'Test'])->save();
    $this->container->set('plugin.manager.block', $manager);
    $this->assertFalse($manager->hasDefinition('system_menu_block:test'));

    $kernel = $this->container->get('kernel');
    (new \ReflectionMethod($kernel, 'resetServices'))->invoke($kernel);
    $this->assertTrue($manager->hasDefinition('system_menu_block:test'));
    $this->assertNotNull($typed_data->getDefinition('entity:menu'));
  }

}
