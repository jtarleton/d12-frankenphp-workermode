<?php

/**
 * @file
 * Installs a local test site in the DDEV database. Local development only.
 *
 * Usage: ddev exec php .ddev/frankenphp/install-site.php
 * Creates the user admin/admin, an editor/editor account and two articles.
 */

declare(strict_types=1);

use Drupal\Core\DrupalKernel;
use Drupal\Core\Installer\Exception\AlreadyInstalledException;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\Request;

if (PHP_SAPI !== 'cli') {
  exit(1);
}
$root = dirname(__DIR__, 2) . '/web';
chdir($root);
$loader = require 'autoload.php';
require_once 'core/includes/install.core.inc';
$db = ['database' => 'db', 'username' => 'db', 'password' => 'db', 'host' => 'db', 'port' => '3306', 'prefix' => ''];
$driver = 'Drupal\mysql\Driver\Database\mysql';
try {
  install_drupal($loader, [
  'interactive' => FALSE,
  'site_path' => 'sites/default',
  'parameters' => ['profile' => 'standard', 'langcode' => 'en'],
  'forms' => [
    'install_settings_form' => ['driver' => $driver, $driver => $db],
    'install_configure_form' => [
      'site_name' => 'FrankenPHP',
      'site_mail' => 'site@example.com',
      'account' => ['name' => 'admin', 'mail' => 'admin@example.com', 'pass' => ['pass1' => 'admin', 'pass2' => 'admin']],
      'enable_update_status_module' => NULL,
      'enable_update_status_emails' => NULL,
    ],
  ],
  ]);
}
catch (AlreadyInstalledException) {
  echo "Already installed, only adding missing content.\n";
}

$request = Request::create(getenv('DDEV_PRIMARY_URL') . '/');
$kernel = DrupalKernel::createFromRequest($request, $loader, 'prod');
$kernel->boot();
$kernel->preHandle($request);
$modules = array_filter(['navigation', 'jsonapi'], fn ($m) => !\Drupal::moduleHandler()->moduleExists($m));
if ($modules) {
  \Drupal::service('module_installer')->install($modules);
}
if (!user_load_by_name('editor')) {
  User::create(['name' => 'editor', 'mail' => 'editor@example.com', 'pass' => 'editor', 'status' => 1, 'roles' => ['content_editor']])->save();
}
if (!NodeType::load('article')) {
  NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
}
Role::load('anonymous')->grantPermission('access content')->save();
Role::load('authenticated')->grantPermission('access content')->save();
foreach (['create', 'edit any', 'delete any'] as $op) {
  Role::load('content_editor')->grantPermission("$op article content")->save();
}
foreach (['One', 'Two'] as $title) {
  Node::create(['type' => 'article', 'title' => "Node $title", 'uid' => 1, 'status' => 1])->save();
}
echo 'Installed Drupal ', \Drupal::VERSION, ' with theme ', \Drupal::config('system.theme')->get('default'), ', admin theme ', \Drupal::config('system.theme')->get('admin'), "\n";
