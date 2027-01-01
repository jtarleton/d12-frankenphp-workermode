<?php

declare(strict_types=1);

namespace Drupal\Tests\worker_probe\Functional;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\language\ConfigurableLanguageManagerInterface;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use Drupal\workspaces\Entity\Workspace;
use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that workspaces and languages stay with the request that uses them.
 */
#[Group('worker_probe')]
#[RunTestsInSeparateProcesses]
class StateIsolationTest extends WorkerIsolationTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'language', 'workspaces', 'views', 'media_library', 'path', 'jsonapi'];

  /**
   * An editor, who can use workspaces.
   */
  private Client $editor;

  /**
   * The account of the editor.
   */
  private UserInterface $account;

  /**
   * Tests the active workspace.
   */
  public function testWorkspace(): void {
    $this->prepare();
    $this->drupalCreateContentType(['type' => 'page']);
    $node = $this->drupalCreateNode(['type' => 'page', 'title' => 'Livetitle']);
    Workspace::create(['id' => 'stage', 'label' => 'Stage'])->save();
    $this->container->get('workspaces.manager')->executeInWorkspace('stage', function () use ($node): void {
      $this->load($node)->setTitle('Stagedtitle')->save();
    });
    $problems = [];

    // An anonymous visitor after an editor who uses a workspace.
    $this->startServer();
    $this->send($this->editor, 'editor', '/worker-isolation/workspace/stage');
    $this->assertStringContainsString('Stagedtitle', $this->body($this->editor, 'editor', "/node/{$node->id()}"));
    $path = "/node/{$node->id()}?after=editor";
    if (!str_contains($this->body($this->visitor(), 'visitor', $path), 'Livetitle')) {
      $problems[] = 'The visitor does not get the live page after the editor.';
    }
    if ($this->state($this->visitor(), 'visitor')['workspace'] !== NULL) {
      $problems[] = 'The visitor has an active workspace after the editor.';
    }
    // The page cache must not keep the page of the workspace.
    $this->startServer();
    if (!str_contains($this->body($this->visitor(), 'visitor', $path), 'Livetitle')) {
      $problems[] = 'A new worker does not serve the live page.';
    }

    // An editor who uses a workspace after an anonymous visitor.
    $this->startServer();
    $this->body($this->visitor(), 'visitor', "/node/{$node->id()}?before=editor");
    if (!str_contains($this->body($this->editor, 'editor', "/node/{$node->id()}"), 'Stagedtitle')) {
      $problems[] = 'The editor does not get the page of the workspace after the visitor.';
    }
    $this->startServer();
    $this->body($this->visitor(), 'visitor', "/node/{$node->id()}?before=edit");
    $this->send($this->editor, 'editor', "/worker-isolation/rename/{$node->id()}?title=Editedtitle");
    if ($this->load($node)->getTitle() !== 'Livetitle') {
      $problems[] = 'The editor changed the live page instead of the workspace.';
    }
    $this->assertSame([], $problems);
  }

  /**
   * Tests access and other data that depends on the route and the visitor.
   */
  public function testNode(): void {
    $this->drupalCreateContentType(['type' => 'page']);
    $this->prepare(['access content', 'edit own page content']);
    [$own, $other] = [1, 2];
    $uid = (int) $this->account->id();
    $this->drupalCreateNode(['type' => 'page', 'uid' => $uid]);
    $this->drupalCreateNode(['type' => 'page', 'uid' => 1]);
    // The alias manager only remembers paths whose prefix has an alias.
    PathAlias::create(['path' => '/node/999', 'alias' => '/other'])->save();
    $this->startServer();
    $problems = [];
    $check = function (Client $client, string $who, int $nid, array $expected, string $query = '') use (&$problems): void {
      $state = json_decode($this->body($client, $who, "/worker-isolation/node/$nid$query"), TRUE);
      foreach ($expected + ['context node' => $nid, 'earlier pagers' => -1, 'page' => 0] as $key => $value) {
        $actual = $key === 'tabs' ? array_values(array_filter($state[$key], fn ($tab) => !str_ends_with($tab, ' denied'))) : $state[$key];
        if ($actual !== $value) {
          $problems[] = "$who on node $nid: $key is " . json_encode($actual) . ' instead of ' . json_encode($value);
        }
      }
    };
    $may = fn (int $nid): array => ['update' => TRUE, 'tabs' => ["node/$nid", "node/$nid/edit"], 'context user' => $uid];
    $may_not = fn (int $nid, int $user): array => ['update' => FALSE, 'tabs' => ["node/$nid"], 'context user' => $user];

    $visitor = $this->visitor();
    $check($this->editor, 'editor', $own, ['page' => 3] + $may($own), '?page=0,3&element=1');
    // The same account on another route, and another account on the same one.
    $check($this->editor, 'editor', $other, $may_not($other, $uid));
    $check($this->editor, 'editor', $own, $may($own));
    $check($visitor, 'visitor', $own, $may_not($own, 0));
    $check($this->editor, 'editor', $own, ['alias' => '/node/1'] + $may($own));
    // Another process adds an alias, and takes the page from the editor.
    PathAlias::create(['path' => '/node/1', 'alias' => '/first'])->save();
    $check($this->editor, 'editor', $own, ['alias' => '/first'] + $may($own));
    // Keep the entity in place, so that only the permission changes.
    $role = Role::load($this->account->getRoles(TRUE)[0]);
    $role->revokePermission('edit own page content')->save();
    $check($this->editor, 'editor', $own, $may_not($own, $uid));
    $role->grantPermission('edit own page content')->save();
    $check($this->editor, 'editor', $own, $may($own));
    Node::load($own)->setOwnerId(1)->save();
    $check($this->editor, 'editor', $own, $may_not($own, $uid));
    $this->assertSame([], $problems);
  }

  /**
   * Tests configuration that another process changes.
   */
  public function testConfiguration(): void {
    $this->prepare();
    $this->startServer();
    $problems = [];
    $age = fn (): string => $this->send($this->visitor(), 'visitor', '/user/login?' . uniqid())->getHeaderLine('Cache-Control');
    $age();
    $this->config('system.performance')->set('cache.page.max_age', 321)->save();
    if (!str_contains($cache_control = $age(), 'max-age=321')) {
      $problems[] = "Cache-Control is $cache_control";
    }

    // Without read-only mode, the request fails for another reason.
    $write = fn (): int => $this->send($this->visitor(), 'writer', '/jsonapi/user/user', [
      'headers' => ['Content-Type' => 'application/vnd.api+json', 'Accept' => 'application/vnd.api+json'],
      'body' => '{"data":{"type":"user--user"}}',
    ], 'POST')->getStatusCode();
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    $this->startServer();
    $this->assertNotSame(405, $write());
    $this->config('jsonapi.settings')->set('read_only', TRUE)->save();
    if (($status = $write()) !== 405) {
      $problems[] = "A write request has status $status in read-only mode";
    }
    $this->assertSame([], $problems);
  }

  /**
   * Tests languages.
   */
  public function testLanguage(): void {
    $this->prepare();
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->drupalCreateContentType(['type' => 'page', 'name' => 'en']);
    FieldStorageConfig::create(['entity_type' => 'node', 'field_name' => 'extra', 'type' => 'string'])->save();
    FieldConfig::create(['entity_type' => 'node', 'bundle' => 'page', 'field_name' => 'extra', 'label' => 'en'])->save();
    $this->config('core.entity_view_mode.node.teaser')->set('label', 'en')->save();
    $languages = $this->container->get('language_manager');
    assert($languages instanceof ConfigurableLanguageManagerInterface);
    $labels = [
      'node.type.page' => 'name',
      'field.field.node.page.extra' => 'label',
      'core.entity_view_mode.node.teaser' => 'label',
    ];
    foreach ($labels as $name => $key) {
      $languages->getLanguageConfigOverride('fr', $name)->set($key, 'fr')->save();
    }
    $this->config('language.negotiation')->set('url.prefixes', ['en' => '', 'fr' => 'fr'])->save();
    $this->rebuildAll();
    $this->startServer();
    $problems = [];
    $keys = ['language', 'local_task language', 'local_action language', 'contextual_link language', 'views language'];
    foreach (['fr' => '/fr', 'en' => ''] as $langcode => $prefix) {
      // Only the second request has the first parameter of the media library.
      $query = $langcode === 'en' ? '?media_library_opener_id=test' : '';
      $state = $this->state($this->visitor(), $langcode, $prefix, $query);
      foreach ($keys as $key) {
        if ($state[$key] !== $langcode) {
          $problems[] = "$key is {$state[$key]} in a request for $langcode";
        }
      }
      foreach ($state['labels'] as $key => $label) {
        if ($label !== $langcode) {
          $problems[] = "The label of the $key is $label in a request for $langcode";
        }
      }
      if (!str_starts_with($state['media library'], $query ? 'The allowed types' : 'The opener ID')) {
        $problems[] = "The media library checked another request in a request for $langcode: {$state['media library']}";
      }
    }
    // Another process changes a language.
    ConfigurableLanguage::load('fr')->setName('Renamed')->save();
    $languages = $this->state($this->visitor(), 'en')['languages'];
    if ($languages['fr'] !== 'Renamed') {
      $problems[] = "The name of the language is still {$languages['fr']}";
    }
    $this->assertSame([], $problems);
  }

  /**
   * Gets the state that a request reports.
   */
  private function state(Client $visitor, string $who, string $prefix = '', string $query = ''): array {
    $state = json_decode($this->body($visitor, $who, "$prefix/worker-isolation/state$query"), TRUE);
    $this->assertIsArray($state);
    return $state;
  }

  /**
   * Gets a page.
   */
  private function body(Client $visitor, string $who, string $path): string {
    $response = $this->send($visitor, $who, $path);
    $this->assertSame(200, $response->getStatusCode(), $path . substr((string) $response->getBody(), 0, 500));
    return (string) $response->getBody();
  }

  /**
   * Loads the live version of a node from the database.
   */
  private function load(NodeInterface $node): NodeInterface {
    return $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($node->id());
  }

  /**
   * Logs in the editor.
   */
  private function prepare(array $permissions = []): void {
    $permissions = $permissions ?: ['administer workspaces', 'administer nodes', 'bypass node access', 'access content'];
    $account = $this->account = $this->drupalCreateUser($permissions);
    $this->editor = $this->visitor();
    $credentials = ['name' => $account->getAccountName(), 'pass' => $account->passRaw];
    $response = $this->send($this->editor, 'editor', '/user/login?_format=json', ['json' => $credentials], 'POST');
    $this->assertSame(200, $response->getStatusCode());
  }

}
