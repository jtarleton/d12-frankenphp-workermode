#!/bin/bash
# Runs a list of "MODE FILE" lines in parallel. Running it again continues.
# Usage: run.sh OUTPUT_DIR LIST PROCESSES
mkdir -p "$1" "$BROWSERTEST_OUTPUT_DIRECTORY"; S=/var/www/html/.ddev/frankenphp/suite
sed -e "s#bootstrap=\"tests/bootstrap.php\"#bootstrap=\"$S/bootstrap.php\"#" -e 's#<extensions>#<extensions><bootstrap class="SuiteServer"/>#' -e 's#<directory>\(\.\./\)\?#&#' /var/www/html/web/core/phpunit.xml.dist > /tmp/phpunit.suite.xml
xargs -a "$2" -P "$3" -L 1 --process-slot-var=SLOT bash $S/one.sh "$1"
