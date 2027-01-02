<?php

/**
 * @file
 * Lists core's test files per type. Usage: php lists.php DIRECTORY.
 *
 * Writes cli.txt (unit, kernel), browser.txt (functional, both modes) and
 * javascript.txt (both modes), each in a fixed random order.
 */

$root = '/var/www/html/web/';
$types = [
  'Unit' => 'cli',
  'Kernel' => 'cli',
  'Functional' => 'browser',
  'FunctionalJavascript' => 'javascript',
  'Build' => 'build',
];
$lists = [];
$files = new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . 'core', FilesystemIterator::SKIP_DOTS)), '/Test\.php$/');
foreach ($files as $file) {
  $path = substr($file->getPathname(), strlen($root));
  $type = match (TRUE) {
    str_starts_with($path, 'core/tests/Drupal/Tests/') => 'Unit',
    str_starts_with($path, 'core/tests/Drupal/KernelTests/') => 'Kernel',
    str_starts_with($path, 'core/tests/Drupal/FunctionalTests/') => 'Functional',
    str_starts_with($path, 'core/tests/Drupal/FunctionalJavascriptTests/') => 'FunctionalJavascript',
    str_starts_with($path, 'core/tests/Drupal/BuildTests/') => 'Build',
    (bool) preg_match('#/tests/src/(Unit|Kernel|FunctionalJavascript|Functional|Build)/#', $path, $matches) => $matches[1],
    default => NULL,
  };
  // An abstract class or a fixture has no tests of its own.
  if ($type && !str_contains($path, '/fixtures/') && !preg_match('/^(abstract class|trait|interface) /m', file_get_contents($file->getPathname()))) {
    $lists[$types[$type]][] = $path;
  }
}
mt_srand(3626107);
foreach ($lists as $name => $paths) {
  sort($paths);
  shuffle($paths);
  $modes = in_array($name, ['browser', 'javascript']) ? ['worker', 'classic'] : ['cli'];
  file_put_contents("$argv[1]/$name.txt", implode('', array_map(fn ($path) => implode('', array_map(fn ($mode) => "$mode $path\n", $modes)), $paths)));
  echo "$name: ", count($paths), " files\n";
}
