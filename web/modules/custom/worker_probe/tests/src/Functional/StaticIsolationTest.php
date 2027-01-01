<?php

declare(strict_types=1);

namespace Drupal\Tests\worker_probe\Functional;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\language\Entity\ContentLanguageSettings;
use Drupal\views\Entity\View;
use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Tests that static variables and PHP settings stay with their request.
 */
#[Group('worker_probe')]
#[RunTestsInSeparateProcesses]
class StaticIsolationTest extends WorkerIsolationTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'views', 'views_ui', 'field', 'content_translation', 'locale'];

  /**
   * Differences from classic mode.
   */
  private array $problems = [];

  /**
   * Tests views that visitors see.
   */
  public function testViews(): void {
    $this->drupalCreateContentType(['type' => 'page']);
    $this->drupalCreateNode(['type' => 'page', 'title' => 'Firsttitle']);
    $filter = [
      'id' => 'title',
      'table' => 'node_field_data',
      'field' => 'title',
      'entity_type' => 'node',
      'entity_field' => 'title',
      'plugin_id' => 'string',
      'operator' => 'contains',
      'exposed' => TRUE,
      'expose' => ['identifier' => 'title', 'operator_id' => 'title_op'],
    ];
    $form = [
      'type' => 'input_required',
      'options' => ['text_input_required' => 'Askfirst', 'text_input_required_format' => NULL],
    ];
    $this->view('required', ['filters' => ['title' => $filter], 'exposed_form' => $form], ['page_1' => $this->page('required')]);
    $options = array_fill_keys(['title_field', 'link_field', 'description_field', 'creator_field', 'date_field'], 'title');
    $options['guid_field_options'] = ['guid_field' => 'title', 'guid_field_is_permalink' => FALSE];
    $feed = [
      'id' => 'feed_1',
      'display_plugin' => 'feed',
      'display_options' => [
        'path' => 'feed.xml',
        'style' => ['type' => 'rss'],
        'row' => ['type' => 'rss_fields', 'options' => $options],
      ],
    ];
    $this->view('feed', [], ['feed_1' => $feed]);
    // Cache the results of this view, and not the page.
    $cache = ['type' => 'time', 'options' => ['results_lifespan' => 3600, 'output_lifespan' => -1]];
    // This operator adds a placeholder to the query.
    $filter = ['exposed' => FALSE, 'operator' => 'shorterthan', 'value' => '99'] + $filter;
    $this->view('cached', ['filters' => ['title' => $filter], 'cache' => $cache], ['page_1' => $this->page('cached')]);
    $this->rebuildAll();

    // A search, and then a visitor who has not searched yet.
    $this->startServer();
    $visitor = $this->visitor();
    $this->check(TRUE, $this->body($visitor, 'search', '/required?title=First'), 'Firsttitle', 'The first search');
    $this->check(TRUE, $this->body($visitor, 'visitor', '/required'), 'Askfirst', 'The page before a search, after another search');
    $this->startServer();
    $this->body($visitor, 'visitor', '/required?2');
    $body = $this->body($visitor, 'search', '/required?title=First&2');
    $this->check(FALSE, $body, 'Askfirst', 'The search after a page without one');

    foreach (['first', 'second'] as $which) {
      $this->check(TRUE, $this->body($visitor, $which, "/feed.xml?$which"), 'Firsttitle', "The $which feed");
    }

    $this->startServer();
    for ($i = 0; $i < 3; $i++) {
      // The view must run again, and find its results.
      $this->container->get('cache.render')->deleteAll();
      $this->body($visitor, 'cached', '/cached');
    }
    $count = (int) $this->container->get('database')->select('cache_data')->condition('cid', 'cached:page_1:results:%', 'LIKE')->countQuery()->execute()->fetchField();
    if ($count !== 1) {
      $this->problems[] = "The same results are cached $count times";
    }
    $this->assertSame([], $this->problems);
  }

  /**
   * Tests the forms of Views UI.
   */
  public function testViewsUi(): void {
    $this->drupalCreateContentType(['type' => 'page']);
    foreach (['one' => 'Alphalabel', 'two' => 'Betalabel'] as $id => $label) {
      $relationship = [
        'id' => 'uid',
        'table' => 'node_field_data',
        'field' => 'uid',
        'plugin_id' => 'standard',
        'entity_type' => 'node',
        'entity_field' => 'uid',
        'admin_label' => $label,
      ];
      $name = ['relationship' => 'uid'] + $this->field('user', 'users_field_data', 'name');
      $this->view($id, ['relationships' => ['uid' => $relationship], 'fields' => ['name' => $name]], []);
    }
    $this->rebuildAll();
    $admin = $this->visitor();
    $this->logIn($admin, $this->drupalCreateUser(['administer views']));
    $this->startServer();
    $this->check(TRUE, $this->body($admin, 'admin', '/admin/structure/views/view/one'), '(Alphalabel) ', 'The form of the first view');
    $body = $this->body($admin, 'admin', '/admin/structure/views/view/two');
    $this->check(TRUE, $body, '(Betalabel) ', 'The form of the second view');
    $this->check(FALSE, $body, '(Alphalabel) ', 'The form of the second view');

    // The names of the buttons must match in the next request.
    $buttons = fn (): array => (new Crawler($this->body($admin, 'admin', '/admin/structure/views/add')))->filter('input[type=submit]')->extract(['value']);
    $first = $buttons();
    if ($changed = array_diff($buttons(), $first)) {
      $this->problems[] = 'The form to add a view has other buttons: ' . implode(', ', $changed);
    }
    $this->assertSame([], $this->problems);
  }

  /**
   * Tests languages and the filter for translations.
   */
  public function testTranslation(): void {
    $this->drupalCreateContentType(['type' => 'page']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    ContentLanguageSettings::loadByEntityTypeBundle('node', 'page')->setLanguageAlterable(TRUE)->setDefaultLangcode('en')->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);
    $this->config('language.negotiation')->set('url.prefixes', ['en' => '', 'fr' => 'fr'])->save();
    FieldStorageConfig::create(['entity_type' => 'node', 'field_name' => 'extra', 'type' => 'string'])->save();
    $field = ['entity_type' => 'node', 'bundle' => 'page', 'field_name' => 'extra'];
    FieldConfig::create($field + ['translatable' => FALSE])->save();
    $this->container->get('entity_display.repository')->getFormDisplay('node', 'page')->setComponent('extra')->save();
    $storage = $this->container->get('locale.storage');
    foreach (['all languages' => 'toutes langues', '- Use default -' => '- Par defaut -'] as $source => $translation) {
      $string = ['source' => $source, 'context' => ''];
      $string = $storage->findString($string) ?? $storage->createString($string)->save();
      $storage->createTranslation(['lid' => $string->getId(), 'language' => 'fr', 'translation' => $translation])->save();
    }
    $this->view('one', [], []);
    $node = $this->drupalCreateNode(['type' => 'page', 'title' => 'Title']);
    $node->addTranslation('fr', ['title' => 'Titre'])->save();
    $this->rebuildAll();
    $editors = [];
    $permissions = [
      'administer nodes',
      'bypass node access',
      'administer views',
      'translate interface',
      'translate any entity',
      'access content',
    ];
    foreach (['one', 'two'] as $who) {
      $editors[$who] = $this->visitor();
      $this->logIn($editors[$who], $this->drupalCreateUser($permissions));
    }
    $this->startServer();

    $this->check(TRUE, $this->body($editors['one'], 'one', "/fr/node/{$node->id()}/edit"), 'toutes langues', 'The French form');
    $body = $this->body($editors['two'], 'two', "/node/{$node->id()}/edit");
    $this->check(FALSE, $body, 'toutes langues', 'The English form');
    $this->check(TRUE, $body, '(all languages)', 'The English form');

    $path = '/admin/structure/views/nojs/handler/one/default/field/title';
    $this->check(TRUE, $this->body($editors['one'], 'one', "/fr$path"), '- Par defaut -', 'The French field settings');
    $this->check(FALSE, $this->body($editors['two'], 'two', $path), '- Par defaut -', 'The English field settings');

    $path = '/admin/config/regional/translate';
    $this->check(TRUE, $this->body($editors['one'], 'one', "$path?string=Secretsearch"), 'Secretsearch', 'The filtered list');
    $this->check(FALSE, $this->body($editors['two'], 'two', $path), 'Secretsearch', 'The list of another translator');
    $this->assertSame([], $this->problems);
  }

  /**
   * Tests what a request leaves behind that fails or changes PHP.
   */
  public function testFailures(): void {
    $this->drupalCreateContentType(['type' => 'page']);
    $node = $this->drupalCreateNode(['type' => 'page', 'title' => 'Title']);
    foreach (['one', 'two'] as $name) {
      FieldStorageConfig::create(['entity_type' => 'node', 'field_name' => $name, 'type' => 'string'])->save();
      FieldConfig::create(['entity_type' => 'node', 'bundle' => 'page', 'field_name' => $name])->save();
    }
    // Without a default, PHP decides about the time zone.
    $this->config('system.date')->set('timezone.default', NULL)->save();
    $account = $this->drupalCreateUser(['access content']);
    $account->set('timezone', 'Pacific/Auckland')->save();
    $this->rebuildAll();
    $visitor = $this->visitor();
    $user = $this->visitor();
    $this->logIn($user, $account);
    $report = fn (Client $client): array => json_decode($this->body($client, 'report', '/worker-isolation/process?' . uniqid()), TRUE);

    $this->startServer();
    $expected = $report($visitor);
    if ($report($user)['time zone'] !== 'Pacific/Auckland') {
      $this->problems[] = 'The user does not have their own time zone';
    }
    $this->body($visitor, 'visitor', '/worker-isolation/change-process');
    foreach ($report($visitor) as $key => $value) {
      if ($value !== $expected[$key]) {
        $this->problems[] = "The $key is " . json_encode($value) . ' instead of ' . json_encode($expected[$key]);
      }
    }

    // A module that somebody adds while the worker runs.
    $directory = $this->siteDirectory . '/modules/added_later';
    mkdir($directory, 0777, TRUE);
    file_put_contents("$directory/added_later.info.yml", "name: Added\ntype: module\ncore_version_requirement: '*'\n");
    if (!$report($visitor)['module']) {
      $this->problems[] = 'The worker does not find a new module';
    }

    // A page that fails while Drupal renders a node, and then the node.
    $this->assertSame(500, $this->send($visitor, 'failure', "/worker-isolation/broken-render/{$node->id()}", replaced: NULL)->getStatusCode());
    $this->check(TRUE, $this->body($visitor, 'visitor', "/node/{$node->id()}"), '<article', 'The node after a failure');
    if ($unfinished = $report($visitor)['unfinished']) {
      $this->problems[] = 'These still seem to be rendered: ' . implode(', ', $unfinished);
    }

    // A field whose deletion fails, and then another one.
    $this->assertSame(500, $this->send($visitor, 'failure', '/worker-isolation/delete-field/one?fail=1', replaced: NULL)->getStatusCode());
    $this->body($visitor, 'visitor', '/worker-isolation/delete-field/two');
    $this->container->get('config.factory')->reset();
    if (!$this->config('field.storage.node.two')->isNew()) {
      $this->problems[] = 'The storage of the field without bundles still exists';
    }
    $this->assertSame([], $this->problems);
  }

  /**
   * Tests that the content permissions can be rebuilt again.
   */
  public function testNodeAccess(): void {
    $this->container->get('module_installer')->install(['node_access_test']);
    $this->drupalCreateContentType(['type' => 'page']);
    $node = $this->drupalCreateNode(['type' => 'page', 'title' => 'Title']);
    $this->container->get('Drupal\node\NodeAccessRebuild')->rebuild();
    $this->rebuildAll();
    $admin = $this->visitor();
    $this->logIn($admin, $this->drupalCreateUser(['rebuild node access permissions', 'access content']));
    $this->startServer();
    foreach (['first', 'second'] as $which) {
      $path = '/admin/reports/status/rebuild';
      $form = (new Crawler($this->body($admin, 'admin', $path), $this->baseUrl . $path))->filter('form')->form();
      $response = $this->send($admin, 'admin', $path, ['form_params' => $form->getValues()], 'POST');
      if (!str_contains($location = $response->getHeaderLine('Location'), '/batch')) {
        $this->problems[] = "The $which rebuild does not start: $location";
      }
      for ($i = 0; $i < 10 && $location; $i++) {
        // Without JavaScript, the page of the batch refreshes itself.
        $response = $this->send($admin, 'admin', substr($location, strlen($this->baseUrl)));
        $location = $response->getHeaderLine('Location') ?: $this->refresh($response);
      }
      if (($status = $this->send($this->visitor(), 'visitor', "/node/{$node->id()}?$which")->getStatusCode()) !== 200) {
        $this->problems[] = "After the $which rebuild, the published page has status $status";
      }
    }
    $this->assertSame([], $this->problems);
  }

  /**
   * Gets the address that a page refreshes to.
   */
  private function refresh(ResponseInterface $response): string {
    $refresh = (new Crawler((string) $response->getBody()))->filter('meta[http-equiv=Refresh]');
    return $refresh->count() ? $this->baseUrl . preg_replace('/^.*?URL=(' . preg_quote($this->baseUrl, '/') . ')?/i', '', $refresh->attr('content')) : '';
  }

  /**
   * Records whether a page has or does not have a text.
   */
  private function check(bool $expected, string $body, string $text, string $page): void {
    if (str_contains($body, $text) !== $expected) {
      $this->problems[] = $page . ($expected ? ' does not have ' : ' has ') . $text;
    }
  }

  /**
   * Creates a view of nodes.
   */
  private function view(string $id, array $options, array $displays): void {
    $default = [
      'id' => 'default',
      'display_plugin' => 'default',
      'display_title' => 'Default',
      'position' => 0,
      'display_options' => $options + [
        'access' => ['type' => 'none'],
        'cache' => ['type' => 'none'],
        'fields' => ['title' => $this->field('node', 'node_field_data', 'title')],
        'row' => ['type' => 'fields'],
      ],
    ];
    View::create([
      'id' => $id,
      'label' => $id,
      'base_table' => 'node_field_data',
      'base_field' => 'nid',
      'display' => ['default' => $default] + $displays,
    ])->save();
  }

  /**
   * Gets a page display.
   */
  private function page(string $path): array {
    return ['id' => 'page_1', 'display_plugin' => 'page', 'display_options' => ['path' => $path]];
  }

  /**
   * Gets a field of a view.
   */
  private function field(string $entity_type, string $table, string $name): array {
    return [
      'id' => $name,
      'table' => $table,
      'field' => $name,
      'plugin_id' => 'field',
      'entity_type' => $entity_type,
      'entity_field' => $name,
    ];
  }

}
