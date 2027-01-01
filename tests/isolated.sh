#!/bin/bash
set -euo pipefail

root=$(cd -- "$(dirname -- "$0")/.." && pwd)
image=${1:?Pass an installed Nextcloud 35 Apache image}
docker image inspect "$image" >/dev/null
umask 077
name="nc-mailcow-lab-$(openssl rand -hex 5)"
lab=$(mktemp -d "/tmp/$name.XXXXXX")
network="$name-network"
nc="$name-nextcloud"
fixture="$name-fixture"
pg="$name-postgres"

clean() {
    local rc=$?
    if (( rc != 0 )); then
        docker logs --tail 12 "$nc" 2>/dev/null || true
        docker logs --tail 12 "$fixture" 2>/dev/null || true
        if [[ -n "${LAB_POSTGRES_IMAGE:-}" ]]; then
            docker logs --tail 12 "$pg" 2>/dev/null || true
        fi
        docker exec "$nc" php -r '
            foreach (@file("/var/www/html/data/nextcloud.log") ?: [] as $line) {
                $entry = json_decode($line, true);
                $message = $entry["message"] ?? "";
                if (is_string($message) && preg_match("/mailcow_integration|MailcowIntegration|Could not resolve|denied/i", $message)) {
                    echo $message, PHP_EOL;
                }
            }
        ' 2>/dev/null || true
    fi
    docker rm -fv "$nc" "$fixture" "$pg" >/dev/null 2>&1 || true
    docker network rm "$network" >/dev/null 2>&1 || true
    rm -f -- "$lab"/{ca.key,ca.crt,ca.srl,server.key,server.csr,server.crt,tls-fixture.php}
    rmdir -- "$lab" 2>/dev/null || true
}
trap clean EXIT

openssl req -new -x509 -nodes -days 1 -newkey rsa:2048 -sha256 \
    -keyout "$lab/ca.key" -out "$lab/ca.crt" -subj '/CN=Mailcow Integration Test CA' >/dev/null 2>&1
openssl req -new -nodes -newkey rsa:2048 -sha256 -keyout "$lab/server.key" \
    -out "$lab/server.csr" -subj '/CN=mailcow.test' -addext 'subjectAltName=DNS:mailcow.test,DNS:localhost' >/dev/null 2>&1
openssl x509 -req -in "$lab/server.csr" -CA "$lab/ca.crt" -CAkey "$lab/ca.key" -CAcreateserial \
    -out "$lab/server.crt" -days 1 -sha256 -copy_extensions copy >/dev/null 2>&1
cp -- "$root/tests/tls-fixture.php" "$lab/tls-fixture.php"

api_key=$(openssl rand -hex 24)
admin_password="Lab9!$(openssl rand -hex 22)"
user_password="Lab9!$(openssl rand -hex 22)"
oidc_client=''
oidc_secret=''
if [[ -n "${LAB_OIDC_APP_DIR:-}" ]]; then
    test -f "$LAB_OIDC_APP_DIR/appinfo/info.xml"
    oidc_client=$(openssl rand -hex 20)
    oidc_secret=$(openssl rand -hex 24)
fi
docker network create --internal "$network" >/dev/null
database=(--database sqlite)
if [[ -n "${LAB_POSTGRES_IMAGE:-}" ]]; then
    docker image inspect "$LAB_POSTGRES_IMAGE" >/dev/null
    pg_password=$(openssl rand -hex 24)
    docker run -d --name "$pg" --network "$network" --memory=384m --pids-limit=64 \
        -e POSTGRES_DB=nextcloud -e POSTGRES_USER=nextcloud -e "POSTGRES_PASSWORD=$pg_password" \
        "$LAB_POSTGRES_IMAGE" >/dev/null
    pg_ready=false
    for attempt in {1..45}; do
        if docker exec "$pg" pg_isready -h 127.0.0.1 -U nextcloud -d nextcloud >/dev/null 2>&1; then
            pg_ready=true
            break
        fi
        sleep 1
    done
    [[ "$pg_ready" == true ]]
    database=(--database pgsql --database-host "$pg" --database-name nextcloud \
        --database-user nextcloud --database-pass "$pg_password")
fi
docker run -d --name "$fixture" --network "$network" --network-alias mailcow.test --memory=128m --pids-limit=24 \
    --mount "type=bind,src=$lab,dst=/fixture,readonly" \
    -e "LAB_API_KEY=$api_key" -e "LAB_OIDC_CLIENT=$oidc_client" --entrypoint php "$image" /fixture/tls-fixture.php >/dev/null
docker run -d --name "$nc" --network "$network" --memory=768m --pids-limit=100 \
    "$image" >/dev/null

ready=false
for attempt in {1..60}; do
    if docker exec "$nc" curl -fsS --max-time 2 http://127.0.0.1/status.php >/dev/null 2>&1; then
        ready=true
        break
    fi
    sleep 1
done
[[ "$ready" == true ]]

occ() { docker exec -i -u www-data -w /var/www/html "$nc" php occ "$@"; }
occ maintenance:install "${database[@]}" --admin-user mailcow-lab-admin --admin-pass "$admin_password"
occ config:system:set trusted_domains 1 --value 127.0.0.1 >/dev/null
occ config:system:set appstoreenabled --type boolean --value false >/dev/null
occ config:system:set loglevel --type integer --value 0 >/dev/null
printf '%s\n' "$user_password" | docker exec -i -u www-data -w /var/www/html "$nc" sh -ec '
    IFS= read -r OC_PASS; export OC_PASS; php occ user:add --password-from-env mailcow-lab-user
' >/dev/null
docker cp "$lab/ca.crt" "$nc:/usr/local/share/ca-certificates/mailcow-lab.crt"
docker exec "$nc" update-ca-certificates >/dev/null
docker cp "$lab/server.crt" "$nc:/etc/apache2/mailcow-lab.crt"
docker cp "$lab/server.key" "$nc:/etc/apache2/mailcow-lab.key"
docker exec "$nc" sh -ec '
    sed -i -E \
        -e "s|^[[:space:]]*SSLCertificateFile[[:space:]]+.*|SSLCertificateFile /etc/apache2/mailcow-lab.crt|" \
        -e "s|^[[:space:]]*SSLCertificateKeyFile[[:space:]]+.*|SSLCertificateKeyFile /etc/apache2/mailcow-lab.key|" \
        /etc/apache2/sites-available/default-ssl.conf
    a2enmod ssl >/dev/null
    a2ensite default-ssl >/dev/null
    apache2ctl -t
'

initial_archive=${LAB_UPGRADE_FROM_ARCHIVE:-${LAB_RELEASE_ARCHIVE:-}}
if [[ -n "$initial_archive" ]]; then
    docker exec -i "$nc" tar -xzf - -C /var/www/html/custom_apps/ < "$initial_archive"
else
    docker cp "$root/mailcow_integration" "$nc:/var/www/html/custom_apps/"
fi
docker exec "$nc" chown -R 33:33 /var/www/html/custom_apps/mailcow_integration
docker exec "$nc" sh -ec 'find /var/www/html/custom_apps/mailcow_integration -name "*.php" -exec php -l {} \;'
occ app:enable mailcow_integration
if [[ -n "$oidc_client" ]]; then
    docker exec "$nc" mkdir -p /var/www/html/custom_apps/oidc
    docker cp "$LAB_OIDC_APP_DIR/." "$nc:/var/www/html/custom_apps/oidc/"
    docker exec "$nc" chown -R 33:33 /var/www/html/custom_apps/oidc
    occ app:enable oidc
    create_oidc_client() {
        local output
        if ! output=$(occ oidc:create --client_id "$1" --client_secret "$oidc_secret" "$2" "$3" 2>&1); then
            printf '%s\n' "${output//"$oidc_secret"/[redacted]}" >&2
            return 1
        fi
    }
    create_oidc_client "$oidc_client" 'Mailcow test' 'https://mailcow.test:8443/'
    create_oidc_client "other$oidc_client" 'Other test' 'https://other.test/'
fi
docker exec -u www-data -w /var/www/html "$nc" php -r '
    require "lib/base.php";
    $app = "mailcow_integration";
    $manager = \OCP\Server::get(\OCP\App\IAppManager::class);
    $manager->loadApp($app);
    foreach ($manager->getAppInfo($app)["settings"] ?? [] as $classes) {
        foreach ($classes as $class) {
            \OCP\Server::get($class);
            echo "PASS framework instantiates ", $class, PHP_EOL;
        }
    }
'
docker cp "$root/tests/endpoint.php" "$nc:/tmp/endpoint-check.php"
docker exec -e MAILCOW_TEST_APP=/var/www/html/custom_apps/mailcow_integration "$nc" php /tmp/endpoint-check.php

# Start the web server with the final configuration and a fresh APCu cache.
docker restart -t 10 "$nc" >/dev/null
docker exec "$nc" curl -fsS --retry 8 --retry-connrefused --max-time 3 https://localhost/status.php >/dev/null

ip=$(docker inspect "$fixture" --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}')
python3 -u "$root/tests/http-check.py" "$nc" "$ip" "$api_key" "$admin_password" "$user_password" "$oidc_client" "$oidc_secret"

if [[ -n "${LAB_POSTGRES_IMAGE:-}" ]]; then
    dump=$(docker exec "$pg" pg_dump --data-only -U nextcloud nextcloud)
    [[ -n "$dump" && "$dump" != *"$api_key"* ]]
    unset dump
    echo 'PASS API key absent from the raw PostgreSQL database'
else
    docker exec "$nc" test -s /var/www/html/data/owncloud.db
    if docker exec "$nc" grep -aFq -- "$api_key" /var/www/html/data/owncloud.db; then
        echo 'The API key is present in cleartext in the database.' >&2
        exit 1
    fi
    echo 'PASS API key absent from the raw SQLite database'
fi
fixture_log=$(docker logs "$fixture" 2>&1)
if grep -E '^GET /must-not-follow$|^(POST|PUT|PATCH|DELETE) ' <<< "$fixture_log" |
    grep -Eqv '^POST (/api/v1/(add|edit)/mailbox|/api/v1/(add|delete)/(alias|app-passwd)|/fixture/(remove|oidc|deny-disable|domain-unavailable|outage))$'; then
    echo 'The fixture received an unexpected request.' >&2
    exit 1
fi
echo 'PASS fixture received only known API methods with redirects disabled'
