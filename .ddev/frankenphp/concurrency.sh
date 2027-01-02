#!/bin/bash
# Runs the tests with several workers, in classic mode and in worker mode.
# Usage: concurrency.sh OUTPUT_DIR
# The tests run one after the other, because each uses the whole machine.
O=$1; mkdir -p "$O"; cd /var/www/html/web
for m in worker classic; do
  WORKER_ISOLATION_MODE=$m WORKER_ISOLATION_RESULTS=$O timeout 400 vendor/bin/phpunit -c core --testdox --filter "ConcurrencyTest::${2:-}" modules/custom/worker_probe/tests/src/Functional > "$O/$m.txt" 2>&1
  echo "=== $m"; sed 's/\x1b\[[0-9;]*m//g' "$O/$m.txt" | grep -aE "^( ✔| ✘|OK|Tests:|Time:)|\+ +[0-9]+ =>|.*(Error|Exception):|^ +│ Failed" | cut -c1-230 | head -60
done
