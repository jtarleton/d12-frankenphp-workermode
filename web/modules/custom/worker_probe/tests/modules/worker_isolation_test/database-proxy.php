<?php

/**
 * @file
 * Passes on connections to a database server, and loses them on purpose.
 *
 * Usage: php database-proxy.php PORT SERVER_HOST SERVER_PORT STATE_FILE
 *
 * The test writes to the state file:
 * - up: Accept connections.
 * - drop: Close all connections, then continue as "up".
 * - down: Close all connections and refuse new ones.
 *
 * Text in a query selects these failures:
 * - lose-query: Close the connection before the server gets the query.
 * - lose-reply: Let the server run the query, and close the connection instead
 *   of passing on the reply.
 * - lose-commit: The same for the next COMMIT on this connection.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
  exit(1);
}
[, $port, $host, $server_port, $file] = $_SERVER['argv'];
$listener = NULL;
/**
 * @var array<int, resource[]> $pairs */
$pairs = [];
/**
 * @var array<int, bool> $armed */
$armed = [];
/**
 * @var array<int, bool> $losing */
$losing = [];
$close = function (int $id) use (&$pairs, &$armed, &$losing): void {
  array_map(fclose(...), $pairs[$id] ?? []);
  unset($pairs[$id], $armed[$id], $losing[$id]);
};
while (TRUE) {
  $state = trim((string) @file_get_contents($file));
  if ($state === 'drop' || $state === 'down') {
    array_map($close, array_keys($pairs));
  }
  if ($state === 'down' && $listener) {
    fclose($listener);
    $listener = NULL;
  }
  if ($state !== 'down' && !$listener) {
    $listener = stream_socket_server("tcp://127.0.0.1:$port") ?: NULL;
  }
  if ($state === 'drop') {
    file_put_contents($file, 'up');
  }
  $read = array_filter([$listener, ...array_merge(...array_values($pairs))]);
  if (!$read) {
    usleep(10000);
    continue;
  }
  $write = $except = NULL;
  if (!stream_select($read, $write, $except, 0, 10000)) {
    continue;
  }
  if ($listener && in_array($listener, $read, TRUE)) {
    $client = stream_socket_accept($listener);
    $server = stream_socket_client("tcp://$host:$server_port");
    stream_set_blocking($client, FALSE);
    stream_set_blocking($server, FALSE);
    $pairs[(int) $client] = [$client, $server];
  }
  foreach ($pairs as $id => [$client, $server]) {
    if (in_array($client, $read, TRUE)) {
      $data = (string) fread($client, 1 << 20);
      if (($data === '' && feof($client)) || str_contains($data, 'lose-query')) {
        $close($id);
        continue;
      }
      if (str_contains($data, 'lose-reply') || (isset($armed[$id]) && str_contains($data, 'COMMIT'))) {
        $losing[$id] = TRUE;
      }
      if (str_contains($data, 'lose-commit')) {
        $armed[$id] = TRUE;
      }
      stream_set_blocking($server, TRUE);
      fwrite($server, $data);
      stream_set_blocking($server, FALSE);
    }
    if (in_array($server, $read, TRUE)) {
      $data = (string) fread($server, 1 << 20);
      if (($data === '' && feof($server)) || isset($losing[$id])) {
        $close($id);
        continue;
      }
      stream_set_blocking($client, TRUE);
      fwrite($client, $data);
      stream_set_blocking($client, FALSE);
    }
  }
}
