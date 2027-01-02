<?php

declare(strict_types=1);

namespace Drupal\worker_isolation_test\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Reports what services remember in their properties.
 */
final class CacheController {

  /**
   * Lists the content that this visitor can see.
   */
  public function content(): JsonResponse {
    $ids = \Drupal::entityTypeManager()->getStorage('node')->getQuery()->accessCheck()->execute();
    return new JsonResponse(array_values($ids));
  }

  /**
   * Reports the address of a video and the fields that Views offers.
   */
  public function report(Request $request): JsonResponse {
    $fields = \Drupal::service('views.views_data_helper')->fetchFields('node_field_data', 'field');
    return new JsonResponse([
      'video' => \Drupal::service('media.oembed.url_resolver')->getResourceUrl('https://video.example.com/1', $request->query->getInt('width')),
      'field' => isset($fields['node__late.late']),
    ]);
  }

}
