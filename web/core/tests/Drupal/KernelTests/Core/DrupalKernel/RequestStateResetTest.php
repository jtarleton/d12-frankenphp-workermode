<?php

declare(strict_types=1);

namespace Drupal\KernelTests\Core\DrupalKernel;

use Drupal\Core\DrupalKernel;
use Drupal\Core\Language\Language;
use Drupal\Core\Session\UserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\TestTools\Attribute\ShareEnvironment;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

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
    'locale',
    'path_alias',
    'system',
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
      'locale.config_manager' => ['translations' => ['old']],
      'menu_link.static.overrides' => ['config' => 'old'],
      'module_handler' => ['hookImplementationLists' => ['old']],
      'page_cache_kill_switch' => ['kill' => TRUE],
      'pager.manager' => ['pagers' => ['old'], 'maxPagerElementId' => 3],
      'Drupal\path_alias\AliasPathMatcher.inner' => ['frontPage' => 'old'],
      'path_alias.manager' => [
        'lookupMap' => ['old'],
        'noPath' => ['old'],
        'noAlias' => ['old'],
        'requestedPaths' => ['old'],
      ],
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
      'string_translation' => ['defaultLangcode' => 'fr'],
      'views.views_data' => [
        'langcode' => 'old',
        'storage' => ['old'],
        'allStorage' => ['old'],
        'fullyLoaded' => TRUE,
        'loading' => TRUE,
      ],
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

}
