#!/bin/bash
# Runs functional tests in parallel against a classic (non-worker) server.
cd /var/www/html/web; mkdir -p /tmp/browser_output
env -u FRANKENPHP_CONFIG frankenphp php-server --listen 127.0.0.1:8888 --root /var/www/html/web > /tmp/classic.log 2>&1 & S=$!
sleep 2; export SIMPLETEST_BASE_URL=http://127.0.0.1:8888
i=0; P=()
for t in "$@"; do ( f=/tmp/fn-$(basename $t .php).txt; vendor/bin/phpunit -c core $t > $f 2>&1; echo "$(basename $t .php): $(grep -aE 'OK|Tests:|No tests' $f | sed 's/\x1b\[[0-9;]*m//g' | tail -1)"; grep -aE -A3 '^[0-9]+\) ' $f | head -12 | cut -c1-300 ) & P+=($!); i=$((i+1)); [ $((i % 5)) = 0 ] && wait "${P[@]}"; done
wait "${P[@]}"; kill $S
