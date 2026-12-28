#!/usr/bin/env bash
# Run the tests in a throwaway WordPress (Docker). No real Untappd account is used: the API is faked.
#   tests/run.sh                  test this checkout
#   tests/run.sh /path/to/plugin  run the same tests against another copy (for example 1.0.4)
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
src=$(cd "${1:-$here/..}" && pwd)
n=nrd-ui-test-$$
cleanup() {
	docker rm -f "$n-db" "$n-wp" >/dev/null 2>&1 || true
	docker network rm "$n" >/dev/null 2>&1 || true
	docker volume rm "$n" >/dev/null 2>&1 || true
}
trap cleanup EXIT
docker network create "$n" >/dev/null
docker volume create "$n" >/dev/null
docker run -d --name "$n-db" --network "$n" --network-alias db --memory 400m \
	-e MARIADB_DATABASE=wp -e MARIADB_USER=wp -e MARIADB_PASSWORD=wp -e MARIADB_RANDOM_ROOT_PASSWORD=1 mariadb:11 >/dev/null
docker run -d --name "$n-wp" --network "$n" --memory 400m --user 33:33 -v "$n:/var/www/html" \
	-e HOME=/tmp wordpress:cli-php8.3 sleep 3600 >/dev/null 2>&1 || true
# The volume starts empty and root owned.
docker exec -u 0 "$n-wp" chown 33:33 /var/www/html
wp() { docker exec "$n-wp" wp "$@"; }
wp core download --quiet
for _ in $(seq 60); do docker exec "$n-db" mariadb -uwp -pwp wp -e 'select 1' >/dev/null 2>&1 && break; sleep 2; done
wp config create --dbhost=db --dbname=wp --dbuser=wp --dbpass=wp --skip-check --quiet
wp core install --url=http://example.test --title=Test --admin_user=admin --admin_password=admin-test-only \
	--admin_email=admin@example.test --skip-email --quiet
dir=/var/www/html/wp-content/plugins/nrd-untappd-importer
docker exec "$n-wp" mkdir -p "$dir"
tar -C "$src" --exclude=.git --exclude=tests -cf - . | docker exec -i "$n-wp" tar -C "$dir" -xf -
docker exec "$n-wp" mkdir -p /var/www/html/nrd-tests
tar -C "$here" -cf - . | docker exec -i "$n-wp" tar -C /var/www/html/nrd-tests -xf -
wp eval-file /var/www/html/nrd-tests/setup.php
wp plugin activate nrd-untappd-importer --quiet
wp eval-file /var/www/html/nrd-tests/integration.php
