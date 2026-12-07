#!/usr/bin/env bash
set -euo pipefail
set +x
umask 077

suite=${1:-smoke}
if (( $# > 1 )) || [[ "$suite" != smoke && "$suite" != reports && "$suite" != photos && "$suite" != matching && "$suite" != notifications && "$suite" != notification-read-state ]]; then
    printf "Usage: %s [smoke|reports|photos|matching|notifications|notification-read-state]\n" "$0" >&2
    exit 2
fi

repo=$(git rev-parse --show-toplevel)
run_name="findit-smoke-$(openssl rand -hex 6)"
work=$(mktemp -d "$RUNNER_TEMP/findit-smoke.XXXXXXXX")
app="$work/app"
db_host="$run_name-db"
web_image="$run_name-php"
network_id=
db_id=
web_id=
built_image=
phase='preparing the runtime'

cleanup() {
    local status=$?
    local cleanup_failed=0
    trap - EXIT
    if (( status != 0 )); then
        printf 'Smoke test failed while %s.\n' "$phase" >&2
    fi
    if [[ -n "$web_id" ]]; then docker rm -fv "$web_id" >/dev/null || cleanup_failed=1; fi
    if [[ -n "$db_id" ]]; then docker rm -fv "$db_id" >/dev/null || cleanup_failed=1; fi
    if [[ -n "$network_id" ]]; then docker network rm "$network_id" >/dev/null || cleanup_failed=1; fi
    if [[ -n "$built_image" ]]; then docker image rm "$built_image" >/dev/null || cleanup_failed=1; fi
    rm -rf -- "$work" || cleanup_failed=1
    if (( cleanup_failed != 0 )); then
        printf 'Could not complete disposable smoke test cleanup.\n' >&2
        if (( status == 0 )); then status=1; fi
    fi
    exit "$status"
}
trap cleanup EXIT

mkdir "$app" "$work/db-bootstrap"
# Copy only committed runtime files. Uploads and private local configuration are never copied.
git -C "$repo" archive HEAD -- .htaccess index.php assets includes pages \
    config/.htaccess config/claims.php config/notifications.php \
    database/.htaccess database/schema.sql database/migrations/001_create_notifications.sql \
    database/seeds/001_categories.sql uploads/.htaccess | tar -xf - -C "$app"
chmod -R a+rX "$app"

root_password=$(openssl rand -hex 24)
app_password=$(openssl rand -hex 24)
printf '%s\n' "$root_password" > "$work/db-bootstrap/root-password"
printf '[client]\nuser=root\npassword=%s\n' "$root_password" > "$work/db-bootstrap/root.cnf"
unset root_password

# The application password belongs only to this fixture.
cat > "$app/config/database.php" <<PHP
<?php

\$pdo = new PDO(
    'mysql:host=findit-db;port=3306;dbname=findit;charset=utf8mb4',
    'findit_smoke',
    '$app_password',
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);
PHP

cat > "$work/apache.conf" <<'APACHE'
ServerName localhost
<Directory /var/www/html>
    AllowOverride All
    Require all granted
</Directory>
APACHE

cat > "$work/smoke.ini" <<'INI'
error_reporting = E_ALL
display_errors = Off
log_errors = On
error_log = /run/findit-php/errors.log
zend.exception_ignore_args = On
session.save_path = /run/findit-php
INI

if [[ "$suite" == photos ]]; then
    cat >> "$work/smoke.ini" <<'INI'
upload_max_filesize = 6M
post_max_size = 8M
INI
fi

# This endpoint exists only inside the disposable Apache container.
cat > "$app/findit-ci-runtime.php" <<'PHP'
<?php

require __DIR__ . '/config/claims.php';

header('Content-Type: application/json');
echo json_encode([
    'sapi' => PHP_SAPI,
    'version' => PHP_VERSION,
    'version_id' => PHP_VERSION_ID,
    'pdo_mysql' => extension_loaded('pdo_mysql') && in_array('mysql', PDO::getAvailableDrivers(), true),
    'fileinfo' => extension_loaded('fileinfo'),
    'mbstring' => extension_loaded('mbstring'),
    'session' => extension_loaded('session'),
    'session_writable' => ini_get('session.save_path') === '/run/findit-php' && is_writable('/run/findit-php'),
    'uploads_writable' => is_writable(__DIR__ . '/uploads'),
    'file_uploads' => (bool) ini_get('file_uploads'),
    'upload_max_filesize' => ini_get('upload_max_filesize'),
    'post_max_size' => ini_get('post_max_size'),
    'logs_all_errors' => error_reporting() === E_ALL && (bool) ini_get('log_errors')
        && ini_get('error_log') === '/run/findit-php/errors.log',
    'claims_enabled' => FINDIT_STUDENT_CLAIMS_ENABLED,
], JSON_THROW_ON_ERROR);
PHP
chmod 0444 "$work/apache.conf" "$work/smoke.ini" "$app/config/database.php" "$app/findit-ci-runtime.php"

phase='building the pinned PHP 8.4 Apache image'
printf '%s\n' "FROM $FINDIT_PHP_IMAGE" 'RUN docker-php-ext-install -j2 pdo_mysql && a2enmod rewrite' |
    docker build --network none --tag "$web_image" -
built_image="$web_image"

phase='starting the private MariaDB instance'
network_id=$(docker network create --internal "$run_name")
db_id=$(docker create --network "$network_id" --network-alias findit-db --hostname "$db_host" \
    --user 0 --tmpfs /var/lib/mysql \
    --mount "type=bind,source=$work/db-bootstrap,target=/run/findit-bootstrap,readonly" \
    --env MARIADB_ROOT_HOST=localhost \
    --env MARIADB_ROOT_PASSWORD_FILE=/run/findit-bootstrap/root-password \
    "$FINDIT_MARIADB_IMAGE")
docker start "$db_id" >/dev/null

db() {
    docker exec --interactive --user 0 "$db_id" \
        mariadb --defaults-extra-file=/run/findit-bootstrap/root.cnf \
        --protocol=SOCKET --batch --skip-column-names "$@"
}

wait_for_mariadb() {
    local container_id=$1
    local startup_seconds=60 probe_seconds=5
    local deadline=$((SECONDS + startup_seconds))
    local remaining limit state status=unknown exit_code=unknown

    while (( (remaining = deadline - SECONDS) > 0 )); do
        limit=$((remaining < probe_seconds ? remaining : probe_seconds))
        if ! state=$({ timeout --signal=KILL "${limit}s" docker container inspect \
            --format '{{.State.Status}} {{.State.ExitCode}}' "$container_id"; } 2>/dev/null); then
            printf 'Could not inspect MariaDB container state (status unavailable, exit code unavailable).\n' >&2
            return 1
        fi
        if [[ ! "$state" =~ ^(created|running|paused|restarting|removing|exited|dead)[[:space:]]+([0-9]+)$ ]]; then
            printf 'MariaDB container returned an unexpected state (status unavailable, exit code unavailable).\n' >&2
            return 1
        fi
        status=${BASH_REMATCH[1]}
        exit_code=${BASH_REMATCH[2]}
        if [[ "$status" != running ]]; then
            printf 'MariaDB container is not running (status %s, exit code %s).\n' "$status" "$exit_code" >&2
            return 1
        fi

        remaining=$((deadline - SECONDS))
        if (( remaining <= 0 )); then
            break
        fi
        limit=$((remaining < probe_seconds ? remaining : probe_seconds))
        # Bound both the Docker client and the healthcheck process inside MariaDB.
        if { timeout --signal=KILL "${limit}s" docker exec "$container_id" \
            timeout --signal=KILL "${limit}s" healthcheck.sh --connect --innodb_initialized; } >/dev/null 2>&1; then
            return 0
        fi
        if (( SECONDS < deadline )); then
            sleep 1
        fi
    done

    printf 'MariaDB did not become ready within %s seconds (last status %s, exit code %s).\n' \
        "$startup_seconds" "$status" "$exit_code" >&2
    return 1
}

wait_for_mariadb "$db_id"

phase='verifying the database identity before import'
db_identity=$(db --database=information_schema --execute="
    SELECT @@hostname, DATABASE(), IF(VERSION() LIKE '11.4.14-MariaDB%', 1, 0),
           (SELECT COUNT(*) FROM SCHEMATA WHERE SCHEMA_NAME = 'findit');
")
expected_identity=$(printf '%s\tinformation_schema\t1\t0' "$db_host")
if [[ "$db_identity" != "$expected_identity" ]]; then
    printf 'Database identity or empty-state check failed. No SQL was imported.\n' >&2
    exit 1
fi
printf 'Verified an isolated MariaDB 11.4.14 instance with no existing FindIT database.\n'

phase='importing the schema, notification migration, and categories'
db < "$app/database/schema.sql"
db --database=findit < "$app/database/migrations/001_create_notifications.sql"
db --database=findit < "$app/database/seeds/001_categories.sql"

phase='creating the limited application account'
user_grant='INSERT ON findit.users'
if [[ "$suite" == notification-read-state ]]; then
    # Only the fixture revokes a test account after sign-in.
    user_grant='INSERT (student_id, full_name, email, password_hash, role, account_status), UPDATE (account_status) ON findit.users'
fi
# Suppress SQL error text here because it could quote the generated password.
if ! db >/dev/null 2>&1 <<SQL
CREATE USER 'findit_smoke'@'%' IDENTIFIED BY '$app_password';
GRANT SELECT ON findit.* TO 'findit_smoke'@'%';
GRANT $user_grant TO 'findit_smoke'@'%';
SQL
then
    printf 'Could not create or grant permissions to the disposable application user.\n' >&2
    exit 1
fi
unset app_password

if [[ "$suite" == reports || "$suite" == photos ]]; then
    db --execute="GRANT INSERT, UPDATE ON findit.items TO 'findit_smoke'@'%';"
elif [[ "$suite" == matching || "$suite" == notifications ]]; then
    # Seed fictional reports in the harness without granting application updates.
    db --execute="GRANT INSERT ON findit.items TO 'findit_smoke'@'%';"
fi

if [[ "$suite" == notifications ]]; then
    db --execute="GRANT INSERT (recipient_id, type, claim_id, lost_item_id, found_item_id, event_key),
        UPDATE (id, read_at, recipient_id, type, claim_id, lost_item_id, found_item_id, event_key) ON findit.notifications TO 'findit_smoke'@'%';"
elif [[ "$suite" == notification-read-state ]]; then
    db --execute="GRANT INSERT (reporter_id, category_id, item_type, title, description, location, status) ON findit.items TO 'findit_smoke'@'%';"
    db --execute="GRANT INSERT (recipient_id, type, lost_item_id, found_item_id, event_key, created_at, read_at, unavailable_at),
        UPDATE (read_at) ON findit.notifications TO 'findit_smoke'@'%';"
fi

phase='starting Apache on the private network'
web_id=$(docker create --network "$network_id" \
    --mount "type=bind,source=$app,target=/var/www/html,readonly" \
    --mount "type=bind,source=$app/uploads/.htaccess,target=/opt/findit-upload-rules,readonly" \
    --mount "type=bind,source=$work/apache.conf,target=/etc/apache2/conf-enabled/findit-ci.conf,readonly" \
    --mount "type=bind,source=$work/smoke.ini,target=/usr/local/etc/php/conf.d/zz-findit-ci.ini,readonly" \
    --mount "type=bind,source=$repo/tests/ci/http.php,target=/opt/findit-ci/http.php,readonly" \
    --mount "type=bind,source=$repo/tests/ci/$suite.php,target=/opt/findit-ci/$suite.php,readonly" \
    --tmpfs /run/findit-php:rw,nosuid,nodev,noexec,uid=33,gid=33,mode=0700 \
    --tmpfs /var/www/html/uploads:rw,nosuid,nodev,noexec,uid=33,gid=33,mode=0700 \
    "$web_image" sh -eu -c '
        install -o www-data -g www-data -m 0400 /opt/findit-upload-rules /var/www/html/uploads/.htaccess
        install -o www-data -g www-data -m 0600 /dev/null /var/www/html/uploads/private-probe.txt
        exec apache2-foreground
    ')
docker start "$web_id" >/dev/null

test_status=0
if [[ "$suite" == notifications || "$suite" == notification-read-state ]]; then
    phase='running the notification privacy preflight'
    docker exec --user www-data "$web_id" php "/opt/findit-ci/$suite.php" --preflight || test_status=$?
fi
if (( test_status == 0 )); then
    phase='running the HTTP suite and checking PHP diagnostics'
    docker exec --user www-data "$web_id" php "/opt/findit-ci/$suite.php" "$db_host" || test_status=$?
fi

# Report counts only. Keep raw logs private.
diagnostics_status=0
if ! startup_errors=$(docker logs "$web_id" 2>&1 | awk '
    /PHP (Warning|Notice|Deprecated|Fatal error|Parse error|Startup):/ { count++ }
    END { print count + 0 }
'); then
    printf 'Could not inspect the Apache container startup diagnostics.\n' >&2
    startup_errors=0
    diagnostics_status=1
fi
if ! php_log_entries=$(docker exec "$web_id" sh -c '
    file=/run/findit-php/errors.log
    if test -f "$file"; then
        awk "/^\\[/ { count++ } END { print count ? count : (NR > 0) }" "$file"
    else
        printf "0\n"
    fi
') || [[ ! "$php_log_entries" =~ ^[0-9]+$ ]]; then
    printf 'Could not inspect the Apache container PHP log (%s Apache log matches).\n' "$startup_errors" >&2
    diagnostics_status=1
elif (( php_log_entries > 0 || startup_errors > 0 )); then
    printf 'PHP diagnostics detected (%s log entries, %s Apache log matches). Raw logs withheld.\n' \
        "$php_log_entries" "$startup_errors" >&2
    diagnostics_status=1
fi
if (( test_status != 0 )); then
    exit "$test_status"
fi
exit "$diagnostics_status"
