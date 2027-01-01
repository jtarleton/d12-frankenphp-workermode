#!/bin/bash
# Runs the tests of static variables in classic and worker mode, all at once.
# Usage: statics.sh OUTPUT_DIR
O=$1; mkdir -p "$O"
T='testViews$ testViewsUi testTranslation testFailures testNodeAccess'
for t in $T; do bash "$(dirname "$0")/isolation.sh" "$O/${t%$}" "StaticIsolationTest::$t" > "$O/${t%$}.txt" 2>&1 & done; wait
for t in $T; do echo "######## ${t%$}"; cat "$O/${t%$}.txt"; done
