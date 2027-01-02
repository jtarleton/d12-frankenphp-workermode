<?php

declare(strict_types=1);

namespace Drupal\worker_isolation_test\Controller;

use Drupal\Core\Session\AccountInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\system\Entity\Menu;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Pages for visitors who come at the same time.
 *
 * @see \Drupal\Tests\worker_probe\Functional\ConcurrencyTest
 */
final class ConcurrencyController {

  /**
   * The account that the "identity" fault carries into the next request.
   */
  private static ?AccountInterface $keptAccount = NULL;

  /**
   * The site name that the "stale" fault keeps.
   */
  private static ?string $keptName = NULL;

  /**
   * Reports who the visitor is, twice, with time for other requests between.
   */
  public function visitor(Request $request): JsonResponse {
    $marker = $request->query->getAlnum('marker');
    $fault = \Drupal::state()->get('worker_isolation_test.fault');
    if ($fault === 'identity') {
      $account = \Drupal::currentUser()->getAccount();
      if (self::$keptAccount) {
        \Drupal::currentUser()->setAccount(self::$keptAccount);
      }
      self::$keptAccount = $account;
    }
    $file = sys_get_temp_dir() . '/' . \Drupal::database()->getPrefix() . 'shared';
    if ($fault === 'shared') {
      file_put_contents($file, $marker);
    }
    $session = $request->getSession();
    if ($request->query->has('remember')) {
      $session->set('worker_isolation_marker', $marker);
      \Drupal::service('tempstore.private')->get('worker_isolation')->set('marker', $marker);
    }
    $first = $this->describe($request);
    usleep(random_int(1000, 15000));
    if ($fault === 'shared') {
      $marker = file_get_contents($file);
    }
    return new JsonResponse(['marker' => $marker, 'same' => $first === $this->describe($request)] + $first);
  }

  /**
   * Describes the visitor.
   */
  private function describe(Request $request): array {
    $account = \Drupal::currentUser();
    return [
      'uid' => (int) $account->id(),
      'mail' => (string) $account->getEmail(),
      'administrator' => $account->hasPermission('administer nodes'),
      'editor' => $account->hasPermission('edit own page content'),
      'session' => $request->getSession()->get('worker_isolation_marker'),
      'store' => \Drupal::service('tempstore.private')->get('worker_isolation')->get('marker'),
      'path' => \Drupal::service('path.current')->getPath(),
      'query' => \Drupal::request()->query->getAlnum('marker'),
      'theme' => \Drupal::theme()->getActiveTheme()->getName(),
    ];
  }

  /**
   * Reports what this worker knows about the site.
   */
  public function site(): JsonResponse {
    // Keep this worker busy, so that other requests go to the other workers.
    usleep(30000);
    $node = Node::load(1);
    $fields = \Drupal::service('entity_field.manager')->getFieldDefinitions('node', 'page');
    $name = \Drupal::config('system.site')->get('name');
    if (\Drupal::state()->get('worker_isolation_test.fault') === 'stale') {
      $name = self::$keptName ??= $name;
    }
    return new JsonResponse([
      'config' => $name,
      'permission' => Role::load('anonymous')->hasPermission('access user profiles'),
      'current permission' => \Drupal::currentUser()->hasPermission('access user profiles'),
      'module' => \Drupal::moduleHandler()->moduleExists('help'),
      'route' => count(\Drupal::service('router.route_provider')->getRoutesByNames(['help.main'])),
      'node' => $node->getTitle(),
      'published' => $node->access('view'),
      'alias' => \Drupal::service('path_alias.manager')->getAliasByPath('/node/1'),
      'field' => isset($fields['field_added']),
      'value' => $node->hasField('field_added') ? $node->get('field_added')->value : NULL,
      'menu' => \Drupal::service('plugin.manager.block')->hasDefinition('system_menu_block:added'),
      'theme' => \Drupal::theme()->getActiveTheme()->getName(),
      'state' => \Drupal::state()->get('worker_isolation_change'),
      'blocked' => User::load(1)->isBlocked(),
      'type' => \Drupal::service('entity_type.bundle.info')->getBundleInfo('node')['page']['label'],
    ]);
  }

  /**
   * Changes one thing about the site.
   */
  public function change(string $kind): JsonResponse {
    match ($kind) {
      'config' => \Drupal::configFactory()->getEditable('system.site')->set('name', 'Changed')->save(),
      'permission' => Role::load('anonymous')->grantPermission('access user profiles')->save(),
      'revoke' => Role::load('anonymous')->revokePermission('access user profiles')->save(),
      'module' => \Drupal::service('module_installer')->install(['help']),
      'uninstall' => \Drupal::service('module_installer')->uninstall(['help']),
      'flush' => drupal_flush_all_caches(),
      'node' => Node::load(1)->setTitle('Changed')->save(),
      'published' => Node::load(1)->setUnpublished()->save(),
      'alias' => PathAlias::create(['path' => '/node/1', 'alias' => '/changed'])->save(),
      'field' => $this->addField(),
      'value' => Node::load(1)->set('field_added', 'Changed')->save(),
      'menu' => $this->addMenu(),
      'theme' => $this->changeTheme(),
      'state' => \Drupal::state()->set('worker_isolation_change', 'Changed'),
      'blocked' => User::load(1)->block()->save(),
      'type' => NodeType::load('page')->set('name', 'Changed')->save(),
    };
    return new JsonResponse('changed');
  }

  /**
   * Creates a node with its author.
   */
  public function create(Request $request): JsonResponse {
    $uid = (int) \Drupal::currentUser()->id();
    $node = Node::create(['type' => 'page', 'title' => $request->query->getAlnum('marker'), 'uid' => $uid]);
    $node->save();
    return new JsonResponse(['id' => (int) $node->id(), 'title' => $node->getTitle(), 'uid' => $uid]);
  }

  /**
   * Adds a field.
   */
  private function addField(): void {
    FieldStorageConfig::create(['entity_type' => 'node', 'field_name' => 'field_added', 'type' => 'string'])->save();
    FieldConfig::create(['entity_type' => 'node', 'bundle' => 'page', 'field_name' => 'field_added', 'label' => 'Added'])->save();
  }

  /**
   * Changes the default theme.
   */
  private function changeTheme(): void {
    \Drupal::service('theme_installer')->install(['default_admin']);
    \Drupal::configFactory()->getEditable('system.theme')->set('default', 'default_admin')->save();
  }

  /**
   * Adds a menu, which has a block.
   */
  private function addMenu(): void {
    Menu::create(['id' => 'added', 'label' => 'Added'])->save();
    // The menu does this itself if the Block module is installed.
    \Drupal::service('plugin.manager.block')->clearCachedDefinitions();
  }

}
