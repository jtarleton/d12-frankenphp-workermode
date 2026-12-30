<?php

/**
 * @file
 * Checks the running FrankenPHP worker for state that leaks between requests.
 *
 * Usage: ddev exec php .ddev/frankenphp/check-leaks.php
 * Requires the site of install-site.php and the worker_probe module:
 * ddev exec php .ddev/frankenphp/cli.php "\Drupal::service('module_installer')->install(['worker_probe']);"
 */

declare(strict_types=1);

define('HOST', getenv('DDEV_HOSTNAME'));
$failures = 0;

function request(string $path, ?string $jar = NULL, array $post = [], array $headers = []): array {
  $ch = curl_init('http://' . HOST . $path);
  $received = [];
  curl_setopt_array($ch, [
    CURLOPT_RESOLVE => [HOST . ':80:127.0.0.1'],
    CURLOPT_RETURNTRANSFER => TRUE,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_HTTPHEADER => $headers,
    CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$received) {
      if (str_contains($line, ':')) {
        [$name, $value] = explode(':', $line, 2);
        $received[strtolower($name)] = trim($value);
      }
      return strlen($line);
    },
  ]);
  if ($jar) {
    curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
  }
  if ($post) {
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
  }
  $body = (string) curl_exec($ch);
  return ['status' => curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'headers' => $received, 'body' => $body];
}

function check(string $label, bool $ok, string $detail = ''): void {
  global $failures;
  $failures += (int) !$ok;
  echo $ok ? 'ok   ' : 'FAIL ', $label, $ok || $detail === '' ? '' : " ($detail)", "\n";
}

function anonymous(): array {
  // A unique query avoids the page cache, so that a user is really needed.
  return request('/user/login?n=' . bin2hex(random_bytes(6)));
}

function nodes(string $body): string {
  preg_match_all('~/node/(\d+)/(?:edit|delete)~', $body, $m);
  $ids = array_unique($m[1]);
  sort($ids);
  return implode(',', $ids);
}

function cli(string $code): void {
  // Changes data like another process does.
  exec('php ' . __DIR__ . '/cli.php ' . escapeshellarg($code) . ' 2>&1', $out, $status);
  if ($status) {
    throw new RuntimeException(implode("\n", $out));
  }
}

$jar = tempnam('/tmp', 'jar');
$login = request('/user/login', $jar, ['name' => 'editor', 'pass' => 'editor', 'form_id' => 'user_login_form', 'op' => 'Log in']);
check('editor can log in', in_array($login['status'], [302, 303], TRUE), "status {$login['status']}");
$uid = request('/user', $jar)['headers']['x-probe-uid'] ?? '?';
check('editor session is used', (int) $uid > 1, "uid $uid");

$first = anonymous();
check('worker keeps running', (int) ($first['headers']['x-probe-count'] ?? 0) > 1, 'count ' . ($first['headers']['x-probe-count'] ?? 'none'));
check('anonymous request after editor runs as anonymous', ($first['headers']['x-probe-uid'] ?? '') === '0', 'uid ' . ($first['headers']['x-probe-uid'] ?? 'none'));
check('container is kept between requests', $first['headers']['x-probe-container'] === anonymous()['headers']['x-probe-container']);

foreach ([1, 2, 1] as $nid) {
  $ids = nodes(request("/node/$nid", $jar)['body']);
  check("local tasks on node $nid link to node $nid", $ids === (string) $nid, "links to node(s) '$ids'");
}

$edit = request('/node/1/edit', $jar);
$has_form = static fn (string $body): bool => (bool) preg_match('~<body[^>]*\bedit-form\b|class="[^"]*\bgin-sticky-form-actions|class="[^"]*form-actions__sticky~', $body);
check('node edit form has its own layout', $edit['status'] === 200 && $has_form($edit['body']), "status {$edit['status']}");
$after = request('/user/login?n=' . bin2hex(random_bytes(6)));
check('edit form layout does not reach the next page', !$has_form($after['body']));

$name = 'Site ' . bin2hex(random_bytes(3));
cli('\Drupal::configFactory()->getEditable("system.site")->set("name", ' . var_export($name, TRUE) . ')->save();');
check('configuration of another process is used', str_contains(anonymous()['body'], $name));
$title = 'Title ' . bin2hex(random_bytes(3));
request('/node/2', $jar);
cli('$n = \Drupal\node\Entity\Node::load(2); $n->setTitle(' . var_export($title, TRUE) . ')->save();');
check('content of another process is used', str_contains(request('/node/2', $jar)['body'], $title));

anonymous();
anonymous();
check('state cache survives between requests', anonymous()['headers']['x-probe-state-cached'] === '1');

$failed = request('/user', $jar, [], ['X-Probe-Throw: 1']);
check('deliberate failure happened', !isset($failed['headers']['x-probe-count']), "status {$failed['status']}");
$next = anonymous();
check('anonymous request after a failed editor request is anonymous', ($next['headers']['x-probe-start-uid'] ?? '') === '0' && ($next['headers']['x-probe-uid'] ?? '') === '0', 'starts as uid ' . ($next['headers']['x-probe-start-uid'] ?? 'none') . ', ends as uid ' . ($next['headers']['x-probe-uid'] ?? 'none'));
check('failed request is not left on the request stack', ($next['headers']['x-probe-stale-request'] ?? '') === '0');

request('/user/login?n=' . bin2hex(random_bytes(6)), NULL, [], ['X-Probe-Lock: 1']);
check('lock of a request is released before the next one', (anonymous()['headers']['x-probe-lock-free'] ?? '') === '1');

request('/user/login?n=' . bin2hex(random_bytes(6)), NULL, [], ['X-Probe-Batch: 1']);
check('batch of a request does not reach the next one', (anonymous()['headers']['x-probe-batch-clean'] ?? '') === '1');

for ($i = 0; $i < 20; $i++) {
  anonymous();
}
$before = (int) anonymous()['headers']['x-probe-memory'];
for ($i = 0; $i < 100; $i++) {
  $last = anonymous();
}
$growth = ((int) $last['headers']['x-probe-memory'] - $before) / 100 / 1024;
check('memory is stable over 100 requests', $growth < 5, sprintf('%.1f KiB per request', $growth));
printf("     memory growth: %.1f KiB per request, %.1f MiB in use\n", $growth, (int) $last['headers']['x-probe-memory'] / 1048576);

unlink($jar);
echo $failures ? "$failures check(s) failed\n" : "All checks passed\n";
exit($failures ? 1 : 0);
