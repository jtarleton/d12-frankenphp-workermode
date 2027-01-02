<?php

/**
 * @file
 * Finds what services still remember after the reset between two requests.
 *
 * One kernel handles many different pages, as an administrator and as an
 * anonymous visitor, and resets its services. Then this compares each service
 * with the same service in a new container. A difference is state that
 * survived. It is not always wrong, but each one needs a reason.
 *
 * Usage: php retained.php [--all]. Run it on a disposable site only.
 */

declare(strict_types=1);

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityHandlerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Drupal\Core\DrupalKernel;
use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\Request;

if (PHP_SAPI !== 'cli') {
  exit(1);
}
putenv('APP_RUNTIME_MODE=web=1&worker=1');
$_SERVER['APP_RUNTIME_MODE'] = $_ENV['APP_RUNTIME_MODE'] = 'web=1&worker=1';
chdir(dirname(__DIR__, 3) . '/web');
$loader = require 'autoload.php';
ob_start();
$new = function () use ($loader): DrupalKernel {
  $kernel = DrupalKernel::createFromRequest(Request::create('http://localhost/'), $loader, 'prod');
  $kernel->boot();
  return $kernel;
};
$kernel = $new();
$container = $kernel->getContainer();
$admin = new class implements AuthenticationProviderInterface {

  /**
   * Whether the visitor is the administrator.
   */
  public bool $on = TRUE;

  public function applies(Request $request) {
    return $this->on;
  }

  public function authenticate(Request $request) {
    return User::load(1);
  }

};
$container->get('authentication_collector')->addProvider($admin, 'audit', 1000, TRUE);

$paths = ['/', '/node/1', '/node/1/edit', '/user/1', '/user/1/edit', '/taxonomy/term/1'];
foreach ($container->get('router.route_provider')->getAllRoutes() as $name => $route) {
  $path = $route->getPath();
  if (!str_contains($path, '{') && (!$route->getMethods() || in_array('GET', $route->getMethods())) && !preg_match('/logout|cron|rebuild|<|batch|phpinfo|\/php$|csrf/', $name . $path) && !$route->getRequirement('_csrf_token')) {
    $paths[] = $path;
  }
}
$codes = [];
foreach ([TRUE, FALSE] as $admin->on) {
  foreach (array_unique($paths) as $path) {
    $request = Request::create('http://localhost' . $path, server: [
      'SCRIPT_NAME' => '/index.php',
      'SCRIPT_FILENAME' => getcwd() . '/index.php',
    ]);
    try {
      $response = $kernel->handle($request);
      $code = $response->getStatusCode();
      ob_start();
      $response->sendContent();
      ob_end_clean();
      $kernel->terminate($request, $response);
    }
    catch (\Throwable $e) {
      $code = get_class($e) . " on $path: " . substr($e->getMessage(), 0, 120);
    }
    $codes[$code] = ($codes[$code] ?? 0) + 1;
  }
}
$same = $container === $kernel->getContainer();
(new ReflectionMethod($kernel, 'resetForNextRequest'))->invoke($kernel);

/**
 * Describes a value, without following other services.
 */
function describe(mixed $value, array $services, int $depth, array $seen = []): mixed {
  if (is_array($value)) {
    return $depth ? array_map(fn ($item) => describe($item, $services, $depth - 1, $seen), $value) : 'array(' . count($value) . ')';
  }
  if (!is_object($value)) {
    return $value;
  }
  $class = get_class($value);
  if (!$depth || isset($services[spl_object_id($value)]) || isset($seen[spl_object_id($value)]) || $value instanceof Closure || $value instanceof UnitEnum || $value instanceof ContainerInterface || $value instanceof DrupalKernel) {
    return $class;
  }
  return [$class => properties($value, $services, $depth - 1, $seen)];
}

/**
 * Describes the properties of an object.
 */
function properties(object $object, array $services, int $depth, array $seen = []): array {
  $seen[spl_object_id($object)] = TRUE;
  $result = [];
  for ($class = new ReflectionClass($object); $class; $class = $class->getParentClass()) {
    foreach ($class->getProperties() as $property) {
      if (!$property->isStatic() && !$property->isVirtual()) {
        $result[$property->getName()] ??= $property->isInitialized($object) ? describe($property->getRawValue($object), $services, $depth, $seen) : '(not set)';
      }
    }
  }
  return $result;
}

$list = function ($container): array {
  $objects = [];
  foreach ($container->getServiceIds() as $id) {
    if ($container->initialized($id) && is_object($service = $container->get($id))) {
      $objects[$id] = $service;
    }
  }
  return $objects;
};
$used = $list($container);
$fresh_container = $new()->getContainer();
$fresh = [];
foreach ($used as $id => $service) {
  try {
    $fresh[$id] = $fresh_container->get($id);
  }
  catch (\Throwable) {
  }
}
$ids = fn (array $objects): array => array_fill_keys(array_map(spl_object_id(...), $objects), TRUE);
$used_ids = $ids($used);
$fresh_ids = $ids($fresh) + $ids($list($fresh_container));
$report = $done = [];
foreach ($used as $id => $service) {
  if (!isset($fresh[$id]) || isset($done[spl_object_id($service)])) {
    continue;
  }
  $done[spl_object_id($service)] = TRUE;
  $a = properties($service, $used_ids, 4);
  $b = properties($fresh[$id], $fresh_ids, 4);
  foreach ($a as $name => $value) {
    if ($value !== ($b[$name] ?? NULL) && json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR) !== json_encode($b[$name] ?? NULL, JSON_PARTIAL_OUTPUT_ON_ERROR)) {
      $report[] = sprintf("%s (%s)::%s\n      kept: %s\n      new:  %s", $id, get_class($service), $name, substr(json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES), 0, 170), substr(json_encode($b[$name] ?? NULL, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES), 0, 90));
    }
  }
}
// Handlers and entities also hold data of the request that created them.
$held = [];
$find = function (mixed $value, string $path, int $depth) use (&$find, &$held): void {
  if (is_array($value) && $depth) {
    foreach ($value as $key => $item) {
      $find($item, "$path [$key]", $depth - 1);
    }
  }
  elseif ($value instanceof EntityHandlerInterface || $value instanceof EntityInterface) {
    $held[] = "$path: " . get_class($value);
  }
};
foreach ($used as $id => $service) {
  for ($class = new ReflectionClass($service); $class; $class = $class->getParentClass()) {
    foreach ($class->getProperties() as $property) {
      if (!$property->isStatic() && !$property->isVirtual() && $property->isInitialized($service)) {
        $find($property->getRawValue($service), "$id::" . $property->getName(), 3);
      }
    }
  }
}
while (ob_get_level()) {
  ob_end_clean();
}
echo count($paths), ' pages twice, status codes ', json_encode($codes), '; container kept: ', $same ? 'yes' : 'NO', "\n", count($used), ' services used, ', count($report), " properties differ from a new service\n", implode("\n", $report), "\n";
echo "\nServices that hold an entity or an entity handler:\n", implode("\n", array_unique($held)), "\n";
