#!/bin/bash
# Starts the throwaway containers on the host: a copy of the code, and a
# database in memory. Usage: up.sh [NAME]. Another name makes another copy of the
# code, for example to compare two versions; the database is shared.
set -e; N=${1:-web}; P=d12-frankenphp-workermode; W=ddev-$P-web; NET=ddev-${P}_default
U=$(docker exec $W stat -c %u /var/www/html/web/index.php)
docker volume create suite-code-$N >/dev/null
docker inspect suite-db >/dev/null 2>&1 || docker run -d --name suite-db --network $NET --tmpfs /var/lib/mysql:size=3g -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=db -e MARIADB_USER=db -e MARIADB_PASSWORD=db mariadb:11.8 --max-connections=400 --innodb-flush-log-at-trx-commit=0 --innodb-buffer-pool-size=768M --skip-log-bin --transaction-isolation=READ-COMMITTED >/dev/null
docker run --rm -u 0 --volumes-from $W:ro -v suite-code-$N:/copy --entrypoint bash $(docker inspect -f '{{.Image}}' $W) -c "
  rsync -a --delete --exclude .git --exclude /web/sites/simpletest --exclude /web/sites/default/files --exclude '/web/sites/default/settings*.php' /var/www/html/ /copy/; mkdir -p /copy/web/sites/simpletest /copy/results; chown $U /copy /copy/web/sites/simpletest /copy/results"
docker run -d --init --name suite-$N --network $NET --sysctl net.ipv4.tcp_tw_reuse=1 --shm-size 512m -v suite-code-$N:/var/www/html -u $U -w /var/www/html -e SIMPLETEST_DB=mysql://db:db@suite-db/db -e SIMPLETEST_BASE_URL=http://localhost -e BROWSERTEST_OUTPUT_DIRECTORY=/tmp/browser_output --entrypoint sleep $(docker inspect -f '{{.Image}}' $W) infinity >/dev/null
# A plain container has assertions off. DDEV and Drupal CI turn them on.
docker exec -u 0 suite-$N bash -c 'printf "zend.assertions=1\napc.enable_cli=1\n" > /etc/php-zts/conf.d/99-suite.ini'
