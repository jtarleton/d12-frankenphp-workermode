<?php

declare(strict_types=1);

namespace Drupal\worker_isolation_access_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;

/**
 * Hides all content, except for users who can see unpublished content.
 */
final class AccessHooks {

  /**
   * Implements hook_node_grants().
   */
  #[Hook('node_grants')]
  public function grants(AccountInterface $account, string $operation): array {
    return $account->hasPermission('view own unpublished content') ? ['worker_isolation' => [1]] : [];
  }

  /**
   * Implements hook_node_access_records().
   */
  #[Hook('node_access_records')]
  public function records(NodeInterface $node): array {
    // No user has this grant.
    return [
      ['realm' => 'worker_isolation', 'gid' => 2, 'grant_view' => 1, 'grant_update' => 0, 'grant_delete' => 0],
    ];
  }

}
