#!/bin/bash
# Repeats the tests with several workers with other seeds and more requests.
# Usage: concurrency-seeds.sh OUTPUT_DIR REQUESTS SEED...
# Each request opens a connection to the database, and Linux keeps the port of
# a closed one for a minute. This waits if there are too many of them.
O=$1; N=$2; shift 2; cd /var/www/html/web; mkdir -p "$O" /tmp/browser_output
waiting() { awk 'NR > 1 && $4 == "06"' /proc/net/tcp | wc -l; }
for seed in "$@"; do for t in ${TESTS:-testVisitors testFailures testRebuild testChanges testWrites testBatches}; do
  while [ "$(waiting)" -gt 12000 ]; do sleep 3; done
  mkdir -p "$O/$seed"; f=$O/$seed/$t
  WORKER_ISOLATION_SEED=$seed WORKER_ISOLATION_REQUESTS=$N WORKER_ISOLATION_RESULTS=$O/$seed timeout 300 vendor/bin/phpunit -c core --filter "ConcurrencyTest::$t" modules/custom/worker_probe/tests/src/Functional > "$f.txt" 2>&1
  echo "seed $seed $t exit $? $(sed 's/\x1b\[[0-9;]*m//g' "$f.txt" | grep -aE '^(OK|Tests:)') $(grep -ahs memory "$f-worker.json")"
  sed 's/\x1b\[[0-9;]*m//g' "$f.txt" | grep -a "=> " | cut -c1-200 | sort | uniq -c | sort -rn | head -6
done; done
