#!/bin/bash

# 校验目录对 www-data 可写，失败时退出。
requireWritable() {
    local d="$1"
    if ! su -s /bin/sh www-data -c "test -w \"$d\" && : > \"$d/.glue-write-test\" && rm -f \"$d/.glue-write-test\""; then
        echo "[启动中止] ${d} 对 www-data 不可写：请检查 rootless 容器目录属主映射，或改用 named volume。" >&2
        exit 1
    fi
}

if [ -n "${TZ}" ] && [ -f "/usr/share/zoneinfo/${TZ}" ]; then
    if ln -snf "/usr/share/zoneinfo/${TZ}" /etc/localtime 2>/dev/null \
        && echo "${TZ}" > /etc/timezone 2>/dev/null \
        && printf 'date.timezone=%s\n' "${TZ}" > /usr/local/etc/php/conf.d/zz-timezone.ini 2>/dev/null; then
        :
    else
        echo "⚠️ 根文件系统只读，无法写入时区文件；PHP 进程改用 TZ 环境变量生效（date.timezone 未设置时自动读取 TZ）" >&2
    fi
fi

# /data/logs 位于只读根文件系统且非挂载点，应用只写其子目录 ci-platform，不做可写探测
for d in /data/db /data/cache /data/backups /data/logs/ci-platform; do
    mkdir -p "$d" || {
        echo "[启动中止] 无法创建数据目录 ${d}" >&2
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
        echo "[启动中止] /data/cache/oidc_rsa.pem 对 www-data 不可读：请检查 rootless 容器目录属主映射。" >&2
        exit 1
    fi
fi

DB_INIT_MAX_RETRIES="${DB_INIT_MAX_RETRIES:-10}"
DB_INIT_RETRY_DELAY="${DB_INIT_RETRY_DELAY:-3}"
i=1
while [ "$i" -le "$DB_INIT_MAX_RETRIES" ]; do
    if php /app/cli/db-init.php; then
        echo "✓ 数据库初始化完成"
        break
    fi
    if [ "$i" -ge "$DB_INIT_MAX_RETRIES" ]; then
        echo "⚠️ 数据库初始化最终失败（cron 首跑会自愈重试）" >&2
        break
    fi
    echo "⚠️ 数据库初始化失败（${i}/${DB_INIT_MAX_RETRIES}），${DB_INIT_RETRY_DELAY}s 后重试" >&2
    sleep "$DB_INIT_RETRY_DELAY"
    i=$((i + 1))
done
chown -R www-data:www-data /data/db 2>/dev/null || true
requireWritable /data/db
exec "$@"
