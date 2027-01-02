#!/bin/bash
# Runs core's tests: browser and JavaScript tests in both modes, the rest once.
# Usage: all.sh OUTPUT_DIR. Running it again continues where it stopped.
O=$1; S=/var/www/html/.ddev/frankenphp/suite; mkdir -p "$O/lists"; php $S/lists.php "$O/lists"
echo "browser $(date +%T)"; bash $S/run.sh "$O" "$O/lists/browser.txt" 8
echo "javascript $(date +%T)"
SUITE_HOST=$(hostname) MINK_DRIVER_ARGS_WEBDRIVER='["chrome", {"browserName":"chrome","goog:chromeOptions":{"w3c":true,"args":["--no-sandbox","--ignore-certificate-errors","--allow-insecure-localhost","--headless","--disable-dev-shm-usage","--disable-gpu","--dns-prefetch-disable"]}}, "http://suite-chrome:4444"]' bash $S/run.sh "$O" "$O/lists/javascript.txt" 6
echo "cli $(date +%T)"; bash $S/run.sh "$O" "$O/lists/cli.txt" 8
echo "done $(date +%T)"
