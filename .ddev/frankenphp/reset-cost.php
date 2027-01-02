<?php

/**
 * @file
 * Measures what the resets cost that the kernel's old list did not have.
 *
 * Usage: ddev exec php .ddev/frankenphp/reset-cost.php [rounds] [old list]
 *
 * The old list is a file with the IDs of the services that were reset before.
 * With "print" instead of a number, this only prints the current list.
 *
 * One kernel handles the same anonymous pages with and without the new resets,
 * in alternating order. Each URL is new, so the page cache never has it.
 * This runs on the command line, without FrankenPHP and without a session.
 */

declare(strict_types=1);

use Drupal\Core\DrupalKernel;
use Symfony\Component\HttpFoundation\Request;

if (PHP_SAPI !== 'cli') {
  exit(1);
}
// Services that the old list did not reset.
const ADDED = [
  'Drupal\path_alias\AliasPathMatcher.inner',
  'account_switcher',
  'comment.manager',
  'entity_display.repository',
  'entity_field.manager',
  'entity_type.bundle.info',
  'language.config_factory_override',
  'path.matcher',
  'plugin.manager.config_translation.mapper',
  'plugin.manager.editor',
  'plugin.manager.menu.contextual_link',
  'plugin.manager.menu.local_action',
  'session_handler.write_safe',
  'string_translation',
  'string_translator.locale.lookup',
  'views.views_data',
  'workspaces.manager',
  'workspaces.repository',
  'workspaces.tracker',
];
chdir(dirname(__DIR__, 2) . '/web');
$loader = require 'autoload.php';
ob_start();
$url = getenv('DDEV_PRIMARY_URL');
$kernel = DrupalKernel::createFromRequest(Request::create("$url/"), $loader, 'prod');
$kernel->boot();
$container = $kernel->getContainer();
$property = new ReflectionProperty($container, 'parameters');
$all = $property->getValue($container);
$old = $all;
if (($argv[1] ?? NULL) === 'print') {
  ob_end_clean();
  exit(implode("\n", array_keys($all['kernel.resettable_services'])) . "\n");
}
$old['kernel.resettable_services'] = isset($argv[2])
  ? array_intersect_key($all['kernel.resettable_services'], array_flip(file($argv[2], FILE_IGNORE_NEW_LINES)))
  : array_diff_key($all['kernel.resettable_services'], array_flip(ADDED));
$skipped = count($all['kernel.resettable_services']) - count($old['kernel.resettable_services']);

$handle = function (string $path) use ($kernel, $url): float {
  $request = Request::create("$url$path?n=" . bin2hex(random_bytes(6)));
  $start = hrtime(TRUE);
  $response = $kernel->handle($request);
  $time = (hrtime(TRUE) - $start) / 1e6;
  if ($response->getStatusCode() !== 200) {
    throw new RuntimeException("$path: {$response->getStatusCode()}");
  }
  $kernel->terminate($request, $response);
  return $time;
};
$times = [];
for ($i = -20; $i < (int) ($argv[1] ?? 300); $i++) {
  foreach (['/node/1', '/user/login'] as $path) {
    foreach ($i % 2 ? ['old', 'new'] : ['new', 'old'] as $mode) {
      $property->setValue($container, $mode === 'old' ? $old : $all);
      $time = $handle($path);
      if ($i >= 0) {
        $times[$path][$mode][] = $time;
      }
    }
  }
}
$same = $container === $kernel->getContainer();
ob_end_clean();
echo "$skipped resets switched off for 'old'; container kept: ", $same ? 'yes' : 'NO, the result is invalid', "\n";
foreach ($times as $path => $modes) {
  array_walk($modes, fn (array &$values) => sort($values));
  $at = fn (string $mode, float $part): float => $modes[$mode][(int) (count($modes[$mode]) * $part)];
  printf("%-12s median %.2f ms with the old list, %.2f ms now (middle half: %.2f to %.2f, %.2f to %.2f)\n", $path, $at('old', 0.5), $at('new', 0.5), $at('old', 0.25), $at('old', 0.75), $at('new', 0.25), $at('new', 0.75));
}
