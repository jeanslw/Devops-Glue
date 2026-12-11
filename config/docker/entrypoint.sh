#!/bin/bash

# Exit if a directory is not writable by www-data.
requireWritable() {
    local d="$1"
    if ! su -s /bin/sh www-data -c "test -w \"$d\" && : > \"$d/.glue-write-test\" && rm -f \"$d/.glue-write-test\""; then
        echo "[STARTUP ABORTED] ${d} is not writable by www-data: check rootless directory ownership mapping or use a named volume." >&2
        exit 1
    fi
}

if [ -n "${TZ}" ] && [ -f "/usr/share/zoneinfo/${TZ}" ]; then
    if ln -snf "/usr/share/zoneinfo/${TZ}" /etc/localtime 2>/dev/null \
        && echo "${TZ}" > /etc/timezone 2>/dev/null \
        && printf 'date.timezone=%s\n' "${TZ}" > /usr/local/etc/php/conf.d/zz-timezone.ini 2>/dev/null; then
        :
    else
        echo "WARNING: read-only root filesystem, cannot write timezone files; PHP uses the TZ environment variable (TZ is read when date.timezone is unset)" >&2
    fi
fi

# /data/logs is on the read-only root filesystem and is not a mount point; the app writes only to ci-platform, so it is excluded from the writability probe
for d in /data/db /data/cache /data/backups /data/logs/ci-platform; do
    mkdir -p "$d" || {
        echo "[STARTUP ABORTED] cannot create data directory ${d}" >&2
        exit 1
    }
    chown www-data:www-data "$d" 2>/dev/null || true
    chmod 0755 "$d" 2>/dev/null || true
    requireWritable "$d"
done

chown -R www-data:www-data /data/db 2>/dev/null || true
chown www-data:www-data /data/cache /data/cache/* 2>/dev/null || true
if [ -f /data/cache/oidc_rsa.pem ]; then
    chown www-data:www-data /data/cache/oidc_rsa.pem 2>/dev/null || true
    chmod 0600 /data/cache/oidc_rsa.pem 2>/dev/null || true
    if ! su -s /bin/sh www-data -c "test -r /data/cache/oidc_rsa.pem"; then
        echo "[STARTUP ABORTED] /data/cache/oidc_rsa.pem is not readable by www-data: check rootless directory ownership mapping." >&2
        exit 1
    fi
fi

DB_INIT_MAX_RETRIES="${DB_INIT_MAX_RETRIES:-10}"
DB_INIT_RETRY_DELAY="${DB_INIT_RETRY_DELAY:-3}"
i=1
while [ "$i" -le "$DB_INIT_MAX_RETRIES" ]; do
    if php /app/cli/db-init.php; then
        echo "OK: Database initialization complete"
        break
    fi
    if [ "$i" -ge "$DB_INIT_MAX_RETRIES" ]; then
        echo "WARNING: database initialization failed after all retries (cron will retry on first run)" >&2
        break
    fi
    echo "WARNING: database initialization failed (${i}/${DB_INIT_MAX_RETRIES}), retrying in ${DB_INIT_RETRY_DELAY}s" >&2
    sleep "$DB_INIT_RETRY_DELAY"
    i=$((i + 1))
done
chown -R www-data:www-data /data/db 2>/dev/null || true
requireWritable /data/db
exec "$@"
