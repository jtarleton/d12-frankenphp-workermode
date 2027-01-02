<?php

/**
 * @file
 * Lists services of core that change a property and are never reset.
 *
 * This reads the code, so it also covers modules that no test page uses, which
 * retained.php can't see. It lists candidates: most of them are harmless.
 */

use Symfony\Component\Yaml\Yaml;

if (PHP_SAPI !== 'cli') {
  exit(1);
}
chdir('/var/www/html/web'); require 'autoload.php';
foreach (array_merge(glob('core/core.services.yml'), glob('core/modules/*/*.services.yml')) as $f) {
  if (basename($f) !== 'core.services.yml' && str_contains($f, '_test')) continue;
  $m = basename($f, '.services.yml'); if ($m !== 'core' && is_dir("core/modules/$m/src")) (require 'autoload.php')->addPsr4("Drupal\\$m\\", "core/modules/$m/src");
  $files[$m] = Yaml::parseFile($f, Yaml::PARSE_CUSTOM_TAGS)['services'] ?? [];
}
foreach ($files as $m => $services) foreach ($services as $id => $d) {
  if (!is_array($d) && $d !== NULL) continue; $d ??= [];
  $c = ltrim($d['class'] ?? $id, '\\'); if (!class_exists($c) || ($d['shared'] ?? TRUE) === FALSE) continue;
  $tags = []; foreach ($d['tags'] ?? [] as $t) $tags[] = is_array($t) ? $t['name'] ?? '' : $t;
  $r = new ReflectionClass($c);
  if (in_array('kernel.reset', $tags) || $r->implementsInterface('Symfony\Contracts\Service\ResetInterface') || is_subclass_of($c, 'Drupal\Core\Plugin\DefaultPluginManager') || is_subclass_of($c, 'Drupal\Core\Cache\CacheCollector') || is_subclass_of($c, 'Drupal\Core\Cache\MemoryBackend')) continue;
  $w = [];
  for ($k = $r; $k; $k = $k->getParentClass()) { if (!$k->getFileName()) break; if (!str_contains($k->getFileName(), '/core/')) continue;
    $src = file($k->getFileName());
    foreach ($k->getMethods() as $me) { if ($me->getDeclaringClass()->name !== $k->name || $me->getFileName() !== $k->getFileName() || $me->isConstructor() || preg_match('/^(set(Container|EventDispatcher|.*Service|StringTranslation|LoggerFactory)|add[A-Z]\w*|__\w+)$/', $me->name)) continue;
      $body = implode('', array_slice($src, $me->getStartLine() - 1, $me->getEndLine() - $me->getStartLine() + 1));
      if (preg_match_all('/(?:\$this->|static::\$|self::\$)(\w+)(?:\[[^\n;=]*\])*\s*(?:\?\?|\.|\+)?=(?![=>])/', $body, $x)) foreach ($x[1] as $p) if ($r->hasProperty($p)) $w["$p"][$me->name] = 1; } }
  if ($w) { echo "$m $id\n"; foreach ($w as $p => $q) echo "    $p: ", implode(', ', array_keys($q)), "\n"; }
}
