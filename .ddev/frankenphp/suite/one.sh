#!/bin/bash
# Runs one test file. Usage: one.sh OUTPUT_DIR MODE FILE (MODE: worker, classic or cli)
O=$1; M=$2; F=$3; S=/var/www/html/.ddev/frankenphp/suite; cd /var/www/html/web
N=$(echo "${F#core/}" | sed 's/\.php$//; s#/#.#g'); R=$O/$M/$N
[ -e "$R.done" ] && exit; mkdir -p "$O/$M"; rm -f "$R".*
export SUITE_PORT=$((21000 + ${SLOT:-0})) SUITE_LOG=$R
if [ "$M" != cli ]; then
  export SUITE_CADDYFILE=/tmp/suite-$SUITE_PORT.caddyfile SIMPLETEST_BASE_URL=http://${SUITE_HOST:-localhost}:$SUITE_PORT
  # A request of a test site goes to the worker. Everything else, such as the
  # first page before the installation, would make the worker boot another site.
  W=""; [ "$M" = worker ] && W="worker {
file /var/www/html/web/index.php
num ${SUITE_WORKERS:-2}
}"
  # SUITE_ADMIN=1 lets a test restart the workers, at port 31000 and up.
  A=off; [ -n "$SUITE_ADMIN" ] && A=localhost:$((SUITE_PORT + 10000))
  { echo "{
admin $A
auto_https off
grace_period 2s
frankenphp {
num_threads 8
php_ini memory_limit 1024M
}
}
:$SUITE_PORT {
root * /var/www/html/web
log {
output file $R.access
format json
}
vars {
drupal_https off
drupal_port $SUITE_PORT
drupal_scheme http
}"
    # The installer and update.php always run in classic mode.
    sed -e '/@frontController file/,$d' -e 's/^\t*php @scriptExists/log_append classic true\n&/' /var/www/html/.ddev/frankenphp/drupal.caddyfile
    E1="env HTTPS {http.vars.drupal_https}
env SERVER_PORT {http.vars.drupal_port}
env REQUEST_SCHEME {http.vars.drupal_scheme}"
    echo "@site {
file
expression \`{http.request.header.User-Agent}.contains('simpletest') || {http.request.header.Cookie}.contains('SIMPLETEST_USER_AGENT')\`
}
handle @site {
log_append $M true
php {
$E1
$W
}
}
@frontController file
log_append classic true
php @frontController {
$E1
}
error 404
}
}"; } > "$SUITE_CADDYFILE"
fi
export BROWSERTEST_OUTPUT_VERBOSE=false
T=$(date +%s); timeout ${SUITE_TIMEOUT:-1500} vendor/bin/phpunit -c /tmp/phpunit.suite.xml $SUITE_ARGS --log-junit "$R.xml" "$F" > "$R.txt" 2>&1; X=$?
echo "$X $(( $(date +%s) - T ))" > "$R.done"; [ -n "$SUITE_KEEP" ] || rm -f "$R.access"; [ -s "$R.server" ] && { grep -vE '"level":"(info|warn)"' "$R.server" | head -200 > "$R.srv"; rm "$R.server"; }; [ -s "$R.srv" ] || rm -f "$R.srv"
exit 0
