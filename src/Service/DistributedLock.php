<?php

declare(strict_types=1);

namespace App\Service;

/**
 * 由原 Database 拆分出的「DistributedLock」职责。
 */
class DistributedLock
{
    private \PDO $pdo;
    private string $driver;

    public function __construct(\PDO $pdo, string $driver)
    {
        $this->pdo = $pdo;
        $this->driver = $driver;
    }

    public function ensureCacheTable(): void
    {
        $pdo = $this->pdo;
        try {
            $pdo->query('SELECT 1 FROM ' . \App\Config\AppConfig::TABLE_CACHE . ' LIMIT 1');
            return;
        } catch (\Throwable $e) {
        }
        $isMySQL = $this->driver === 'mysql';
        $ddl = $isMySQL
        ? 'CREATE TABLE IF NOT EXISTS ' . \App\Config\AppConfig::TABLE_CACHE . ' (cache_key VARCHAR(255) PRIMARY KEY, `value` MEDIUMTEXT NOT NULL, expires_at INTEGER) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        : 'CREATE TABLE IF NOT EXISTS ' . \App\Config\AppConfig::TABLE_CACHE . ' (cache_key TEXT PRIMARY KEY, value TEXT NOT NULL, expires_at INTEGER)';
        Database::buildTable($pdo, \App\Config\AppConfig::TABLE_CACHE, $ddl);
    }

    /** 获取迁移锁后执行临界区；锁表缺失时先补建 ci_cache 再抢锁，仍不可用才退化为直跑 */
    public function runExclusively(string $waitKey, \Closure $critical): void
    {
        $token = $this->tryAcquireLock(Database::MIGRATION_LOCK_KEY, Database::MIGRATION_LOCK_TTL);
        if ($token !== null) {
            try {
                $critical();
            } finally {
                $this->releaseLock(Database::MIGRATION_LOCK_KEY, $token);
            }
            return;
        }
        if (!$this->lockTableAvailable()) {
            // 旧表名收口（cache → ci_cache）尚未迁移时不得抢先建表，否则挡住 RENAME；此一次性场景仍直跑
            $legacy = array_search(\App\Config\AppConfig::TABLE_CACHE, \App\Config\AppConfig::LEGACY_TABLE_NAMES, true);
            if (Database::tableExists($this->pdo, (string) $legacy)) {
                $critical();
                return;
            }
            $this->ensureCacheTable();
            $token = $this->tryAcquireLock(Database::MIGRATION_LOCK_KEY, Database::MIGRATION_LOCK_TTL);
            if ($token !== null) {
                try {
                    $critical();
                } finally {
                    $this->releaseLock(Database::MIGRATION_LOCK_KEY, $token);
                }
                return;
            }
            $critical();
            return;
        }
        $timeout  = Database::$migrationWaitOverride ?? Database::MIGRATION_WAIT_TIMEOUT_SECONDS;
        $interval = Database::$migrationPollOverride ?? Database::MIGRATION_POLL_INTERVAL_SECONDS;
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            usleep((int) round($interval * 1000000));
            if (Database::isVersionCurrent(Database::recordedVersion($this->pdo, $waitKey))) {
                return;
            }
            $token = $this->tryAcquireLock(Database::MIGRATION_LOCK_KEY, Database::MIGRATION_LOCK_TTL);
            if ($token !== null) {
                try {
                    $critical();
                } finally {
                    $this->releaseLock(Database::MIGRATION_LOCK_KEY, $token);
                }
                return;
            }
        }
        $token = $this->tryAcquireLock(Database::MIGRATION_LOCK_KEY, Database::MIGRATION_LOCK_TTL);
        if ($token !== null) {
            try {
                $critical();
            } finally {
                $this->releaseLock(Database::MIGRATION_LOCK_KEY, $token);
            }
            return;
        }
        throw new \RuntimeException('Timed out waiting for the database migration lock; another process may be migrating, so the operation was stopped to avoid a concurrency race');
    }

    public function lockTableAvailable(): bool
    {
        try {
            $this->pdo->query('SELECT 1 FROM ' . \App\Config\AppConfig::TABLE_CACHE . ' LIMIT 1');
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 尝试获取指定名称的互斥锁：先清理过期锁再插入持锁记录，主键冲突即表示已被占用
     *
     * @param string $name       锁名称
     * @param int    $ttlSeconds 锁过期秒数
     * @return string|null 成功返回持锁令牌，锁已被占用或写入失败返回 null
     */
    public function tryAcquireLock(string $name, int $ttlSeconds = 600): ?string
    {
        try {
            $pdo   = $this->pdo;
            $key   = 'lock:' . $name;
            $now   = time();
            $token = gethostname() . ':' . getmypid() . ':' . bin2hex(random_bytes(4));
            $pdo->prepare("DELETE FROM " . \App\Config\AppConfig::TABLE_CACHE . " WHERE cache_key = ? AND expires_at <= ?")
                ->execute([$key, $now]);
            $pdo->prepare("INSERT INTO " . \App\Config\AppConfig::TABLE_CACHE . " (cache_key, value, expires_at) VALUES (?, ?, ?)")
                ->execute([$key, $token, $now + $ttlSeconds]);
            return $token;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function releaseLock(string $name, string $token): void
    {
        try {
            $pdo = $this->pdo;
            $pdo->prepare("DELETE FROM " . \App\Config\AppConfig::TABLE_CACHE . " WHERE cache_key = ? AND value = ?")
                ->execute(['lock:' . $name, $token]);
        } catch (\Throwable $e) {
        }
    }
}
