<?php

declare(strict_types=1);

namespace Drupal\worker_isolation_test\Controller;

use Drupal\Core\Access\AccessResultReasonInterface;
use Drupal\node\NodeInterface;
use Drupal\workspaces\WorkspaceInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Reports and changes state that services keep.
 */
final class StateController {

  /**
   * Reports the state that this request works with.
   */
  public function state(Request $request): JsonResponse {
    $language_manager = \Drupal::languageManager();
    $state = [
      'uid' => (int) \Drupal::currentUser()->id(),
      'language' => $language_manager->getCurrentLanguage()->getId(),
      'languages' => array_map(fn ($language) => (string) $language->getName(), $language_manager->getLanguages()),
      'workspace' => \Drupal::service('workspaces.manager')->getActiveWorkspace()?->id(),
    ];
    // These have no public method that returns the language they work with.
    foreach (['local_task', 'local_action', 'contextual_link'] as $type) {
      $manager = \Drupal::service("plugin.manager.menu.$type");
      $manager->getDefinitions();
      $key = $this->read($manager, 'cacheKey');
      $state["$type language"] = substr($key, strrpos($key, ':') + 1);
    }
    // Labels from configuration that can be translated.
    if (isset(\Drupal::service('entity_type.bundle.info')->getBundleInfo('node')['page'])) {
      $fields = \Drupal::service('entity_field.manager')->getFieldDefinitions('node', 'page');
      $state['labels'] = [
        'bundle' => (string) \Drupal::service('entity_type.bundle.info')->getBundleInfo('node')['page']['label'],
        'view mode' => (string) \Drupal::service('entity_display.repository')->getViewModes('node')['teaser']['label'],
        'field' => isset($fields['extra']) ? (string) $fields['extra']->getLabel() : NULL,
      ];
    }
    $views_data = \Drupal::service('views.views_data');
    $views_data->get('node_field_data');
    $state['views language'] = $this->read($views_data, 'langcode');
    // The media library reads its parameters from the request.
    $access = \Drupal::service('media_library.ui_builder')->checkAccess(\Drupal::currentUser());
    $state['media library'] = $access instanceof AccessResultReasonInterface ? $access->getReason() : NULL;
    return new JsonResponse($state);
  }

  /**
   * Reports what depends on the node in the route and on the visitor.
   */
  public function node(NodeInterface $node, Request $request): JsonResponse {
    $tasks = \Drupal::service('plugin.manager.menu.local_task')->getLocalTasks('entity.node.canonical')['tabs'];
    $contexts = \Drupal::service('context.repository')
      ->getRuntimeContexts(['@node.node_route_context:node', '@user.current_user_context:current_user']);
    $pagers = \Drupal::service('pager.manager');
    $state = [
      'update' => $node->access('update'),
      'tabs' => array_map(fn (array $tab) => $tab['#link']['url']->getInternalPath() . ($tab['#access']->isAllowed() ? '' : ' denied'), $tasks),
      'context node' => (int) $contexts['@node.node_route_context:node']->getContextValue()->id(),
      'context user' => (int) $contexts['@user.current_user_context:current_user']->getContextValue()->id(),
      'alias' => \Drupal::service('path_alias.manager')->getAliasByPath('/node/' . $node->id()),
      'earlier pagers' => $pagers->getMaxPagerElementId(),
    ];
    $state['page'] = $pagers->createPager(100, 10, $request->query->getInt('element'))->getCurrentPage();
    return new JsonResponse($state);
  }

  /**
   * Activates a workspace for this visitor.
   */
  public function workspace(string $id): JsonResponse {
    $workspace = \Drupal::entityTypeManager()->getStorage('workspace')->load($id);
    assert($workspace instanceof WorkspaceInterface);
    \Drupal::service('workspaces.manager')->setActiveWorkspace($workspace);
    return new JsonResponse(['ok' => TRUE]);
  }

  /**
   * Renames a node in the workspace of this visitor.
   */
  public function rename(NodeInterface $node, Request $request): JsonResponse {
    $node->setTitle($request->query->getAlnum('title'))->save();
    return new JsonResponse(['ok' => TRUE]);
  }

  /**
   * Reads a property.
   */
  private function read(object $service, string $property): mixed {
    return (new \ReflectionProperty($service, $property))->getValue($service);
  }

}
