<?php

/**
 * @file
 * Compares two result directories by test ID, in both directions.
 *
 * Usage: php compare.php RESULTS [worker] [classic] [--files].
 * --files prints "MODE FILE" lines, which run.sh can repeat.
 */

$options = array_values(array_filter(array_slice($argv, 1), fn ($argument) => $argument !== '--files'));
[$root, $a, $b] = $options + [1 => 'worker', 2 => 'classic'];

/**
 * Reads all results of one mode, keyed by test ID.
 */
function results(string $directory): array {
  $tests = $files = [];
  foreach (glob("$directory/*.done") as $done) {
    $name = substr($done, 0, -5);
    [$exit, $seconds] = explode(' ', trim(file_get_contents($done)));
    $files[basename($name)] = ['exit' => (int) $exit, 'seconds' => (int) $seconds];
    $xml = @simplexml_load_file("$name.xml");
    foreach ($xml ? $xml->xpath('//testcase') : [] as $case) {
      $problem = $case->error[0] ?? $case->failure[0] ?? $case->warning[0] ?? NULL;
      $status = match (TRUE) {
        isset($case->error) => 'error',
        isset($case->failure) => 'failure',
        isset($case->skipped) => 'skipped',
        default => 'passed',
      };
      // The message starts with the test ID. Values that differ per run go.
      $tests[$case['class'] . '::' . $case['name']] = [
        'status' => $status,
        'file' => basename($name),
        'message' => preg_replace('/\s+/', ' ', substr(implode("\n", array_slice(explode("\n", trim((string) $problem)), 1)), 0, 330)),
      ];
    }
    if (!$xml) {
      $tests["(no report) " . basename($name)] = [
        'status' => 'no report',
        'file' => basename($name),
        'message' => "exit $exit after $seconds s",
      ];
    }
  }
  return [$tests, $files];
}

[$left, $left_files] = results("$root/$a");
[$right, $right_files] = results("$root/$b");
if (in_array('--files', $argv)) {
  $repeat = [];
  foreach ([$left, $right] as $tests) {
    foreach ($tests as $id => $test) {
      if (($left[$id]['status'] ?? '') !== ($right[$id]['status'] ?? '')) {
        $repeat[$test['file']] = TRUE;
      }
    }
  }
  foreach (array_keys($repeat) as $file) {
    foreach ([$a, $b] as $mode) {
      // The name of a result is the path with dots instead of slashes.
      echo "$mode core/", strtr($file, '.', '/'), ".php\n";
    }
  }
  exit;
}
foreach ([$a => [$left, $left_files], $b => [$right, $right_files]] as $mode => [$tests, $files]) {
  $counts = array_count_values(array_column($tests, 'status'));
  ksort($counts);
  $exits = array_count_values(array_column($files, 'exit'));
  ksort($exits);
  echo "$mode: ", count($files), ' files, ', count($tests), ' tests; ', http_build_query($counts, '', ', '), '; exit codes ', http_build_query($exits, '', ', '), '; ', array_sum(array_column($files, 'seconds')), " s\n";
}
if ($a !== $b) {
  $requests = ['worker' => 0, 'classic' => 0, 'static' => 0, 'errors' => 0];
  $reused = 0;
  foreach (glob("$root/$a/*.requests") as $file) {
    foreach (file($file) as $line) {
      $entry = json_decode($line, TRUE);
      foreach ($requests as $key => $value) {
        $requests[$key] += $entry[$key];
      }
      // With two workers, a third request reaches one that was used before.
      $reused += $entry['worker'] > 2;
    }
  }
  echo "$a requests: ", http_build_query($requests, '', ', '), "; tests that certainly reused a worker: $reused\n";
  foreach ([[$a, $left, $b, $right], [$b, $right, $a, $left]] as [$name, $tests, $other, $others]) {
    echo "\nWorse in $name than in $other:\n";
    foreach ($tests as $id => $test) {
      $status = $others[$id]['status'] ?? 'missing';
      if ($test['status'] !== $status && !in_array($test['status'], ['passed', 'skipped'])) {
        echo "- $id: {$test['status']}, $other $status\n    {$test['message']}\n";
      }
      elseif ($status === 'missing' || ($test['status'] === 'skipped' && $status === 'passed')) {
        echo "- $id: {$test['status']}, $other $status\n";
      }
    }
  }
}
echo "\nFailed in ", $a === $b ? $a : 'both', ":\n";
foreach ($left as $id => $test) {
  if (!in_array($test['status'], ['passed', 'skipped']) && ($right[$id]['status'] ?? '') === $test['status']) {
    echo "- $id: {$test['status']}\n    {$test['message']}\n";
  }
}
