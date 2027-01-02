<?php

declare(strict_types=1);

namespace Drupal\Tests\worker_probe\Functional;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Database\Database;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\media\OEmbed\Provider;
use Drupal\node\NodeAccessRebuild;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests services that remember an answer for the next question.
 */
#[Group('worker_probe')]
#[RunTestsInSeparateProcesses]
class CacheIsolationTest extends WorkerIsolationTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'media', 'views', 'worker_isolation_access_test'];

  /**
   * Tests that a user loses the access to all content with the permission.
   */
  public function testAccessToAllContent(): void {
    \Drupal::service(NodeAccessRebuild::class)->rebuild();
    $this->drupalCreateContentType(['type' => 'page']);
    $node = $this->drupalCreateNode(['type' => 'page']);
    // A row without a node gives access to all content.
    Database::getConnection()->insert('node_access')
      ->fields([
        'nid' => 0,
        'langcode' => '',
        'fallback' => 1,
        'realm' => 'worker_isolation',
        'gid' => 1,
        'grant_view' => 1,
        'grant_update' => 0,
        'grant_delete' => 0,
      ])
      ->execute();
    $account = $this->drupalCreateUser(['access content', 'view own unpublished content']);
    $this->startServer();
    $member = $this->visitor();
    $this->logIn($member, $account);
    $content = fn (): array => json_decode($this->body($member, 'member', '/worker-isolation/content'), TRUE);
    $problems = [];
    $this->assertSame([$node->id()], $content());
    $role = Role::load($account->getRoles(TRUE)[0]);
    $role->revokePermission('view own unpublished content')->save();
    if ($content() !== []) {
      $problems[] = 'The user still sees all content without the permission.';
    }
    $role->grantPermission('view own unpublished content')->save();
    if ($content() !== [$node->id()]) {
      $problems[] = 'The user does not see the content with the permission.';
    }
    $this->assertSame([], $problems);
  }

  /**
   * Tests the address of a video and the list of fields.
   */
  public function testAnswers(): void {
    $endpoint = [
      'url' => 'https://video.example.com/oembed',
      'schemes' => ['https://video.example.com/*'],
    ];
    $this->container->get('keyvalue')->get('media')->set('oembed_providers', [
      'data' => ['Test' => new Provider('Test', 'https://video.example.com', [$endpoint])],
      'expires' => time() + 3600,
    ]);
    $this->drupalCreateContentType(['type' => 'page']);
    $this->startServer();
    $report = fn (int $width): array => json_decode($this->body($this->visitor(), 'visitor', "/worker-isolation/cache?width=$width"), TRUE);
    $problems = [];
    foreach ([200, 800] as $width) {
      if (!str_contains($video = $report($width)['video'], "maxwidth=$width")) {
        $problems[] = "The address for a width of $width is $video";
      }
    }
    // Another process adds a field.
    $this->assertFalse($report(200)['field']);
    $this->refreshVariables();
    FieldStorageConfig::create(['entity_type' => 'node', 'field_name' => 'late', 'type' => 'string'])->save();
    FieldConfig::create(['entity_type' => 'node', 'bundle' => 'page', 'field_name' => 'late', 'label' => 'Late'])->save();
    if (!$report(200)['field']) {
      $problems[] = 'Views does not offer the new field.';
    }
    $this->assertSame([], $problems);
  }

  /**
   * Tests an entry that another process adds after a request missed it.
   */
  public function testVariation(): void {
    $this->startServer();
    $report = fn (string $query = ''): mixed => json_decode($this->body($this->visitor(), 'visitor', "/worker-isolation/variation$query"), TRUE)['data'];
    $store = fn () => \Drupal::service('variation_cache_factory')->get('default')->set(['worker_isolation_variation'], 'stored', new CacheableMetadata(), new CacheableMetadata());
    $problems = [];
    $this->assertNull($report());
    $store();
    if ($report() !== 'stored') {
      $problems[] = 'The entry of another process is not found.';
    }
    \Drupal::cache()->delete('worker_isolation_variation');
    $this->assertNull($report());
    $store();
    $report('?delete=1');
    if (\Drupal::cache()->get('worker_isolation_variation')) {
      $problems[] = 'The entry of another process is not deleted.';
    }
    $this->assertSame([], $problems);
  }

}
