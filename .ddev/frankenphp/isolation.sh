#!/bin/bash
# Runs the isolation tests in classic and worker mode at the same time.
# Usage: isolation.sh OUTPUT_DIR [phpunit filter]
cd /var/www/html/web; O=$1; mkdir -p "$O" /tmp/browser_output
T=modules/custom/worker_probe/tests/src/Functional
for m in classic worker; do WORKER_ISOLATION_MODE=$m WORKER_ISOLATION_EVIDENCE=$O/$m.jsonl WORKER_ISOLATION_RESULTS=$O timeout 280 vendor/bin/phpunit -c core $T ${2:+--filter "$2"} > "$O/$m.txt" 2>&1 & done; wait
for m in classic worker; do echo "=== $m"; sed 's/\x1b\[[0-9;]*m//g' "$O/$m.txt" | grep -aE "^(OK|Tests:|[0-9]+\) |\+ |- |[-+] +[0-9]|Failed|.*(Error|Exception):)" | cut -c1-200 | head -70; done
