#!/bin/bash
# Runs the unit and kernel tests of everything that the static fixes touch.
# Usage: statics-related.sh OUTPUT_DIR
cd /var/www/html/web; O=$1; mkdir -p "$O" /tmp/browser_output
K=core/tests/Drupal/KernelTests/Core; M=core/modules
run() { # name, paths
  n=$1; shift
  i=0
  for p in "$@"; do [ -e "$p" ] && timeout 560 vendor/bin/phpunit -c core --log-junit "$O/$n-$((i++)).xml" "$p"; done > "$O/$n.txt" 2>&1
}
run views $M/views/tests/src/Kernel/{Handler,Entity} &
run views2 $M/views/tests/src/Kernel/{Plugin,Wizard} $M/views/tests/src/Kernel/*Test.php $M/views_ui/tests/src/Kernel &
run field $M/field/tests/src/Kernel $M/image/tests/src/Kernel $M/content_translation/tests/src/Kernel &
run node $M/node/tests/src/Kernel $M/locale/tests/src/Kernel $K/{Batch,Extension,Recipe,DrupalKernel} &
run package $M/package_manager/tests/src/{Unit,Kernel} &
run config core/tests/Drupal/Tests/{Component/Utility,Core/Batch,Core/Recipe,Core/Config,Core/Extension,Core/Entity,Core/DrupalKernel} $M/{views,views_ui,field,image,locale,content_translation,node}/tests/src/Unit $K/{Config,Field} $K/Entity/EntityViewBuilderTest.php &
wait
# Totals, and the tests that did not pass.
php -r '$n = $s = 0; $bad = []; foreach (glob($argv[1] . "/*.xml") as $f) { $x = @simplexml_load_file($f); if (!$x) { echo "no report: $f\n"; continue; } foreach ($x->xpath("//testcase") as $c) { $n++; $s += isset($c->skipped); if (isset($c->error) || isset($c->failure)) { $m = trim((string) ($c->error[0] ?? $c->failure[0])); $bad[] = $c["class"] . "::" . $c["name"] . " | " . substr(preg_replace("/\s+/", " ", $m), 0, 260); } } } echo "$n tests, $s skipped, ", count($bad), " failed\n", implode("\n", $bad), "\n";' "$O"
grep -aE 'PHP Fatal|Fatal error' "$O"/*.txt | cut -c1-300 | sort -u | head
