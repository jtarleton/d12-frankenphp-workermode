#!/bin/bash
# Runs the suites that cover the worker patches in parallel and lists failures.
cd /var/www/html/web; mkdir -p /tmp/browser_output; T=core/tests/Drupal; D=$(mktemp -d)
r() { n=$1; shift; vendor/bin/phpunit -c core --log-junit "$D/$n.xml" "$@" > "$D/$n.txt" 2>&1; echo "$n: $(grep -aE 'OK|Tests:' "$D/$n.txt" | sed 's/\x1b\[[0-9;]*m//g' | tail -1)"; }
r unit-kernel $T/Tests/Core/DrupalKernel & r unit-session $T/Tests/Core/Session & r unit-dispatcher $T/Tests/Core/EventDispatcher & r unit-etm $T/Tests/Core/Entity/EntityTypeManagerTest.php &
r kernel-kernel $T/KernelTests/Core/DrupalKernel & r kernel-bootstrap $T/KernelTests/Core/Bootstrap & r worker core/modules/system/tests/src/Functional/DrupalKernel/PersistentKernelTest.php & wait
php -r 'foreach (glob($argv[1]."/*.xml") as $f) { $x = @simplexml_load_file($f); if (!$x) { echo "no report: $f\n"; continue; } foreach ($x->xpath("//testcase[error or failure]") as $c) { $m = trim((string) ($c->error[0] ?? $c->failure[0])); echo "  - ", basename(str_replace("\\", "/", $c["class"])), "::", $c["name"], " | ", substr(preg_replace("/\s+/", " ", $m), 0, 230), "\n"; } }' "$D"
