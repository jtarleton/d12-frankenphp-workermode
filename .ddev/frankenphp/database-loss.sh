#!/bin/bash
# Runs the tests that lose the database, in classic and worker mode at once.
# Usage: database-loss.sh OUTPUT_DIR
O=$1; mkdir -p "$O"
T='testIdle testDuringRequest testRetryControl'
for t in $T; do bash "$(dirname "$0")/isolation.sh" "$O/$t" "DatabaseLossTest::$t" > "$O/$t.txt" 2>&1 & done; wait
for t in $T; do echo "######## $t"; cat "$O/$t.txt"; done
