<?php

/**
 * @file
 * Lets browser tests restart the workers after they change settings.php.
 *
 * A worker reads settings.php once, so a site has to restart its workers after
 * such a change. This changes UiHelperTrait::drupalGet() in a throwaway copy of
 * core, to check that nothing else makes these tests fail. Never use it on the
 * code of a site. It only has an effect with SUITE_ADMIN=1.
 *
 * Usage: restart-patch.php PATH_OF_UI_HELPER_TRAIT
 */

$code = file_get_contents($argv[1]);
if (str_contains($code, 'SUITE_ADMIN')) {
  exit("The file already has the change\n");
}
$restart = <<<'CODE'
    if (getenv('SUITE_ADMIN')) {
      static $suite_settings = NULL;
      $hash = md5((string) @file_get_contents(DRUPAL_ROOT . '/' . $this->siteDirectory . '/settings.php'));
      if ($suite_settings !== NULL && $suite_settings !== $hash) {
        $context = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Length: 0']]);
        if (!file_get_contents('http://localhost:' . (getenv('SUITE_PORT') + 10000) . '/frankenphp/workers/restart', FALSE, $context)) {
          throw new \RuntimeException('The workers were not restarted');
        }
      }
      $suite_settings = $hash;
    }

CODE;
$code = preg_replace_callback('/  protected function drupalGet\([^{]*\{\n/', fn (array $match): string => $match[0] . $restart, $code, count: $count);
if ($count !== 1) {
  fwrite(STDERR, "drupalGet() was not found\n");
  exit(1);
}
file_put_contents($argv[1], $code);
