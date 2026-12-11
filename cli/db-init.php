<?php

/**
 * 数据库初始化 CLI（建表 + 种子 + 标记 schema 当前）。
 * 容器 entrypoint 在 supervisord 启动前调用。
 *
 * DB_AUTO_MIGRATE=false（手动建库模式）时只补种子；建表或补列请跑 database/*.sql 或 cli/migrate.php。
 *
 * 退出码：0 = 完成；1 = 致命错误（库连不上 / 建表失败）。
 */

require __DIR__ . '/bootstrap.php';

use App\Config\AppConfig;
use App\Service\Database;

try {
    Database::getPdo();   // 内部含 bootstrap()：建表 + 种子 + 自检
} catch (\Throwable $e) {
    fwrite(STDERR, "ERROR: database initialization failed: {$e->getMessage()}\n");
    if (!Database::isAutoMigrateEnabled()) {
        $driverCode = $e instanceof \PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;
        $kind       = Database::classifyMigrationError((string) $e->getMessage(), (string) $e->getCode(), $driverCode);
        if ($kind === 'unreachable') {
            fwrite(STDERR, "NOTE: database unreachable or credentials rejected; check DB_HOST/DB_PORT/DB_USER/DB_PASS/DB_NAME and network connectivity.\n");
        } else {
            $script = envVal('DB_DRIVER', 'mysql') === 'mysql' ? 'mysql_init.sql' : 'sqlite_init.sql';
            fwrite(STDERR, "NOTE: DB_AUTO_MIGRATE=false (manual schema mode); the app will not create tables or add columns automatically.\n");
            fwrite(STDERR, "      Run database/{$script} first, or run php cli/migrate.php with a DDL-capable account.\n");
        }
    }
    exit(1);
}

echo 'OK: Database initialization complete (driver=' . Database::driver() . ', app_version=' . AppConfig::APP_VERSION . ")\n";
exit(0);
