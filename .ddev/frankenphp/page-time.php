<?php

/**
 * @file
 * Measures how long the running site takes for anonymous pages.
 *
 * Usage: ddev exec php .ddev/frankenphp/page-time.php [requests per page]
 *
 * Run it before and after a change, a few times in turn. "New" pages have an
 * address that is not in the page cache yet.
 */

declare(strict_types=1);

$count = (int) ($argv[1] ?? 400);
$curl = curl_init();
curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => TRUE, CURLOPT_TIMEOUT => 20]);
foreach (['/node/1' => 'cached', '/user/login' => 'cached', '/node/1?n=' => 'new', '/user/login?n=' => 'new'] as $path => $kind) {
  $times = [];
  for ($i = -10; $i < $count; $i++) {
    curl_setopt($curl, CURLOPT_URL, "http://localhost$path" . ($kind === 'new' ? bin2hex(random_bytes(6)) : ''));
    $start = hrtime(TRUE);
    curl_exec($curl);
    $time = (hrtime(TRUE) - $start) / 1e6;
    if (curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
      exit("$path failed\n");
    }
    if ($i >= 0) {
      $times[] = $time;
    }
  }
  sort($times);
  printf("%-15s %-7s median %.2f ms, p95 %.2f ms\n", strtok($path, '?'), $kind, $times[intdiv($count, 2)], $times[intdiv($count * 95, 100)]);
}
