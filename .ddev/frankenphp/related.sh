#!/bin/bash
# Runs the unit and kernel tests of everything that the reset changes touch.
# Usage: related.sh OUTPUT_DIR
cd /var/www/html/web; O=$1; mkdir -p "$O" /tmp/browser_output
U=core/tests/Drupal/Tests/Core; K=core/tests/Drupal/KernelTests/Core; M=core/modules
run() { # name, paths
  n=$1; shift
  i=0
  for p in "$@"; do [ -e "$p" ] && timeout 280 vendor/bin/phpunit -c core --log-junit "$O/$n-$((i++)).xml" "$p"; done > "$O/$n.txt" 2>&1
}
run unit $U/Menu $U/StringTranslation $U/Session $U/Routing $U/Render $U/Entity $U/Path $U/Pager $U/Plugin $U/Ajax $U/EventSubscriber $U/PageCache $U/DrupalKernel $U/DependencyInjection $U/Extension &
run units $M/{language,locale,workspaces,views,path_alias,media_library,media,config_translation,jsonapi,update,comment,editor,system,serialization,syslog,layout_builder,announcements_feed}/tests/src/Unit &
run core $K/DrupalKernel $K/Menu $K/Routing $K/Path $K/Pager $K/Session $K/StringTranslation $K/EventSubscriber $K/Queue $K/Render $K/Plugin &
run entity $K/Entity/Entity{TypeTest,FieldTest,DisplayRepositoryTest,AccessControlHandlerTest,TranslationTest,BundleFieldTest}.php $M/{language,locale,path_alias,config_translation}/tests/src/Kernel &
run workspaces $M/{workspaces,editor,comment,update,syslog,serialization}/tests/src/Kernel &
run media $M/{media_library,media,layout_builder,announcements_feed}/tests/src/Kernel $M/views/tests/src/Kernel/{ViewsDataTest,TestViewsTest,ViewExecutableTest}.php $M/system/tests/src/Kernel/{Block,Breadcrumb,SecurityAdvisories} &
wait
# Totals, and the tests that did not pass.
php -r '$n = $s = 0; $bad = []; foreach (glob($argv[1] . "/*.xml") as $f) { $x = @simplexml_load_file($f); if (!$x) { echo "no report: $f\n"; continue; } foreach ($x->xpath("//testcase") as $c) { $n++; $s += isset($c->skipped); if (isset($c->error) || isset($c->failure)) { $m = trim((string) ($c->error[0] ?? $c->failure[0])); $bad[] = basename(str_replace("\\", "/", $c["class"])) . "::" . $c["name"] . " | " . substr(preg_replace("/\s+/", " ", $m), 0, 260); } } } echo "$n tests, $s skipped, ", count($bad), " failed\n", implode("\n", $bad), "\n";' "$O"
grep -aE 'PHP Fatal|Fatal error' "$O"/*.txt | cut -c1-300 | sort -u | head
