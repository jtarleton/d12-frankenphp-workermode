<?php

declare(strict_types=1);

namespace Drupal\worker_isolation_test\Controller;

use Drupal\Component\Utility\Environment;
use Drupal\Component\Utility\Timer;
use Drupal\Core\Entity\EntityViewBuilder;
use Drupal\Core\Extension\ExtensionDiscovery;
use Drupal\Core\Theme\Plugin\IconExtractor\SvgExtractor;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\NodeInterface;
use Drupal\views\Plugin\views\display\Page;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Reports and changes state that belongs to the PHP process.
 */
final class ProcessController {

  /**
   * Reports the state that this request starts with.
   */
  public function report(): JsonResponse {
    return new JsonResponse([
      'time zone' => date_default_timezone_get(),
      'configuration sync' => \Drupal::service('config.installer')->isSyncing(),
      'time limit' => ini_get('max_execution_time'),
      'XML error mode' => libxml_use_internal_errors(),
      'timer' => isset((new \ReflectionProperty(Timer::class, 'timers'))->getValue()['isolation']),
      'page of a view' => Page::getPageRenderArray() !== NULL,
      'unfinished' => array_keys((new \ReflectionProperty(EntityViewBuilder::class, 'recursionKeys'))->getValue()),
      'module' => isset((new ExtensionDiscovery(\Drupal::root()))->scan('module')['added_later']),
    ]);
  }

  /**
   * Changes state in the way that core does.
   */
  public function change(): JsonResponse {
    // Cron does this.
    Environment::setTimeLimit(240);
    Timer::start('isolation');
    Timer::stop('isolation');
    // This is the first line of SvgExtractor::extractSvg().
    // @see \Drupal\Core\Theme\Plugin\IconExtractor\SvgExtractor::extractSvg()
    assert(class_exists(SvgExtractor::class));
    libxml_use_internal_errors(TRUE);
    // A recipe does this, and does not undo it after an error.
    \Drupal::service('config.installer')->setSyncing(TRUE);
    // ViewPageController does this.
    $build = ['#markup' => 'earlier'];
    Page::setPageRenderArray($build);
    return new JsonResponse(['ok' => TRUE]);
  }

  /**
   * Fails while a node is rendered.
   */
  public function brokenRender(NodeInterface $node): array {
    $build = \Drupal::entityTypeManager()->getViewBuilder('node')->view($node);
    $build['broken'] = ['#pre_render' => [fn () => throw new \RuntimeException('Deliberate failure while rendering.')]];
    return $build;
  }

  /**
   * Deletes the storage of a field, or the field.
   */
  public function deleteField(string $name, Request $request): JsonResponse {
    if ($request->query->has('fail')) {
      \Drupal::service('event_dispatcher')->addListener('config.delete', fn () => throw new \RuntimeException('Deliberate failure while deleting.'));
      FieldStorageConfig::loadByName('node', $name)->delete();
    }
    FieldConfig::loadByName('node', 'page', $name)->delete();
    return new JsonResponse(['ok' => TRUE]);
  }

}
