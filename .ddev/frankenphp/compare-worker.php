<?php

/**
 * @file
 * Compares pages from a long-running kernel with pages from new PHP processes.
 *
 * Usage:
 * ddev exec php .ddev/frankenphp/compare-worker.php [--reset-container] [path]
 * - --reset-container: Reset the whole container between requests.
 * - path: The Drupal root to test. Defaults to web/.
 *
 * Requires the site of install-site.php. Empties its page and render caches.
 *
 * Use check-leaks.php to test the running FrankenPHP worker for known leaks.
 * This script looks for unknown ones: it compares the status, the user and the
 * whole page. It uses PHP's built-in web server and not FrankenPHP, so it also
 * works for commits that do not support worker mode.
 */

declare(strict_types=1);

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceModifierInterface;
use Drupal\Core\DrupalKernel;
use Symfony\Component\HttpFoundation\Request;

if (PHP_SAPI === 'cli-server') {
  // This is the child process. Handle all requests of the job with one kernel.
  ob_start();
  $job = json_decode(getenv('COMPARE_JOB'), TRUE);
  chdir($job['root']);
  // Load the parent class before PHP declares the anonymous class.
  $autoloader = require $job['root'] . '/autoload.php';
  $kernel = new class('compare_worker', $autoloader) extends DrupalKernel implements ServiceModifierInterface {

    /**
     * {@inheritdoc}
     */
    public function discoverServiceProviders(): void {
      parent::discoverServiceProviders();
      $this->serviceProviderClasses['app']['compare_worker'] = $this;
    }

    /**
     * {@inheritdoc}
     */
    public function alter(ContainerBuilder $container): void {
      // BigPipe flushes the output, so that later requests of this process
      // cannot send headers or start a session.
      if ($container->hasDefinition('placeholder_strategy.big_pipe')) {
        $container->removeDefinition('placeholder_strategy.big_pipe');
      }
    }

  };
  $results = [];
  foreach ($job['requests'] as $i => [$path, $cookies, $post]) {
    if ($i && $job['reset_container']) {
      $kernel->resetContainer();
    }
    [$_GET, $_POST, $_COOKIE] = [[], $post, $cookies];
    // PHP keeps the session ID for the whole process, but FrankenPHP clears it
    // between requests. Do not let a visitor write to the previous session.
    session_id((string) reset($cookies));
    $request = Request::create('http://localhost' . $path, $post ? 'POST' : 'GET', $post, $cookies, [], [
      'SCRIPT_NAME' => '/index.php',
      'SCRIPT_FILENAME' => $job['root'] . '/index.php',
    ]);
    $_SERVER = $request->server->all() + $_SERVER;
    $response = $kernel->handle($request);
    ob_start();
    $response->sendContent();
    $body = ob_get_clean();
    $container = $kernel->getContainer();
    $uid = $container->initialized('current_user') ? (int) $container->get('current_user')->id() : NULL;
    $session = [session_name() => session_id()];
    $kernel->terminate($request, $response);
    if (session_status() === PHP_SESSION_ACTIVE) {
      session_write_close();
    }
    // Let the next request build its page, because a cached page hides leaks.
    foreach (['cache_page', 'cache_dynamic_page_cache', 'cache_render'] as $table) {
      try {
        $kernel->getContainer()->get('database')->delete($table)->execute();
      }
      catch (\Exception) {
        // The table is created when the cache is first used.
      }
    }
    $results[] = ['status' => $response->getStatusCode(), 'uid' => $uid, 'body' => $body, 'session' => $session];
  }
  ob_end_clean();
  echo json_encode($results, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
  return;
}

/**
 * Handles requests with one kernel in a new PHP process.
 */
function run(string $root, array $requests, bool $reset_container = FALSE): array {
  $socket = stream_socket_server('tcp://127.0.0.1:0');
  $address = stream_socket_get_name($socket, FALSE);
  fclose($socket);
  $log = tempnam(sys_get_temp_dir(), 'compare-worker');
  $job = json_encode(['root' => $root, 'requests' => $requests, 'reset_container' => $reset_container], JSON_THROW_ON_ERROR);
  $command = [PHP_BINARY, '-d', 'memory_limit=1G', '-S', $address, __FILE__];
  $output = ['file', $log, 'a'];
  $server = proc_open($command, [1 => $output, 2 => $output], $pipes, NULL, ['COMPARE_JOB' => $job] + getenv());
  $ch = curl_init("http://$address/");
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => TRUE, CURLOPT_TIMEOUT => 300, CURLOPT_NOPROXY => '127.0.0.1']);
  for ($i = 0; $i < 100 && ($json = curl_exec($ch)) === FALSE && curl_errno($ch) === CURLE_COULDNT_CONNECT; $i++) {
    usleep(50000);
  }
  proc_terminate($server);
  proc_close($server);
  $results = json_decode((string) $json, TRUE);
  if (!is_array($results) || count($results) !== count($requests)) {
    throw new RuntimeException("The PHP process failed:\n" . file_get_contents($log) . strip_tags((string) $json));
  }
  unlink($log);
  return $results;
}

/**
 * Removes values that are different for each response.
 */
function normalize(array $result): array {
  $result['body'] = preg_replace([
    // Navigation link IDs. Some have the length of a token, so replace them
    // before the tokens.
    '/navigation-link--[a-z0-9-]+/',
    // Form build IDs and tokens.
    '/"form-[\w-]{36,43}"/',
    '/"[\w-]{43}"/',
    '/\?token=[^"&]+/',
    // Views DOM IDs.
    '/js-view-dom-id-[0-9a-f]{64}|views_dom_id:[0-9a-f]{64}|"[0-9a-f]{64}"/',
    // Random element IDs.
    '/-\d{6,10}(?=["\s])/',
    '/--[\w-]{8,12}(?=["\s])/',
    // Elapsed times and timestamps.
    '/\d+ (?:second|minute|hour|day|week|month|year)s?(?: \d+ (?:second|minute|hour|day|week|month)s?)?/',
    '/value="\d{10}"/',
  ], '~', $result['body']);
  unset($result['session']);
  return $result;
}

$arguments = array_slice($argv, 1);
$root = realpath(array_values(array_diff($arguments, ['--reset-container']))[0] ?? dirname(__DIR__, 2) . '/web');

$credentials = [
  'name' => 'admin',
  'pass' => 'admin',
  'form_id' => 'user_login_form',
  'op' => 'Log in',
];
$login = run($root, [['/user/login', [], $credentials]])[0];
if ($login['uid'] !== 1) {
  throw new RuntimeException("Could not log in as admin: status {$login['status']}.");
}
$admin = $login['session'];
$anonymous = [];
$requests = array_map(static fn (array $request): array => [...$request, []], [
  ['/admin/content', $admin],
  ['/node/1', $anonymous],
  ['/user/login', $anonymous],
  ['/node/2/edit', $admin],
  ['/node/1', $admin],
  ['/admin/content', $anonymous],
  ['/missing', $anonymous],
  ['/user/1', $admin],
  ['/user/1', $anonymous],
  ['/admin/content?page=1&title=Node', $admin],
  ['/', $admin],
  ['/', $anonymous],
  ['/user/password', $anonymous],
  ['/node/2', $admin],
  ['/node/2', $anonymous],
  ['/admin/people', $admin],
  ['/admin/structure/types', $admin],
  ['/node/1?destination=/admin', $admin],
]);

$fresh = array_map(static fn (array $request): array => normalize(run($root, [$request])[0]), $requests);
$control = array_map(static fn (array $request): array => normalize(run($root, [$request])[0]), $requests);
// Handle every request once before the requests to compare, in another order.
$worker = array_slice(run($root, [...array_reverse($requests), ...$requests], in_array('--reset-container', $arguments, TRUE)), count($requests));

$wrong = $unstable = 0;
foreach ($requests as $i => [$path, $cookies]) {
  $unstable += (int) ($fresh[$i] !== $control[$i]);
  $actual = normalize($worker[$i]);
  $same = $actual === $fresh[$i];
  $wrong += (int) !$same;
  printf("%-4s %-34s %-9s", $same ? 'ok' : 'FAIL', $path, $cookies ? 'admin' : 'anonymous');
  if (!$same) {
    printf(' new process: %d uid %s, worker: %d uid %s', $fresh[$i]['status'], $fresh[$i]['uid'] ?? '-', $actual['status'], $actual['uid'] ?? '-');
    if ($fresh[$i]['body'] !== $actual['body']) {
      $start = max(0, strspn($fresh[$i]['body'] ^ $actual['body'], "\0") - 30);
      foreach (['new process' => $fresh[$i], 'worker' => $actual] as $label => $result) {
        printf("\n       %-12s %s", $label, preg_replace('/\s+/', ' ', substr($result['body'], $start, 110)));
      }
    }
  }
  echo "\n";
}
printf("%d of %d responses are wrong\n", $wrong, count($requests));
if ($unstable) {
  printf("The comparison is not reliable: %d responses differ between two new processes.\n", $unstable);
}
exit($wrong || $unstable ? 1 : 0);
