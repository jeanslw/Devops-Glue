<?php

/**
 * 离线清理 ci_pipeline_artifacts 过期 tag CLI
 *
 * 用法：
 *   php cli/cleanup-pipeline-tags.php
 *
 * 说明：
 * 例如每小时：0 * * * * php /path/to/cli/cleanup-pipeline-tags.php >> /data/logs/tag-cleanup.log 2>&1
 *
 * 退出码：0 = 完成（含开关未开启 / 镜像仓库未配置 / 不可达而安全跳过）；1 = 致命错误（库连不上、表缺失或异常）。
 */

require __DIR__ . '/bootstrap.php';

use App\Config\AppConfig;
use App\Service\AppSettingRepository;
use App\Service\Database;
use App\Service\I18nService;
use App\Service\HarborService;
use App\Service\PipelineTagService;
use App\Service\PlatformConnectionRepository;
use App\Service\Registry\DockerRegistryProvider;
use App\Service\Registry\HarborProvider;
use GuzzleHttp\Client;

try {
    $pdo = Database::getPdo();
} catch (\Throwable $e) {
    fwrite(STDERR, "ERROR: database initialization failed: {$e->getMessage()}\n");
    exit(1);
}

try {
    $cleanupRow = $pdo->query("SELECT value FROM " . AppConfig::TABLE_APP_SETTINGS . " WHERE setting_key = 'stale_tag_cleanup_enabled'")->fetch();
    $cleanupEnabled = $cleanupRow && $cleanupRow['value'] === '1';
} catch (\Throwable $e) {
    $cleanupEnabled = false;
}
if (!$cleanupEnabled) {
    echo "Skipped: stale tag cleanup is disabled in admin settings (stale_tag_cleanup_enabled=0).\n";
    exit(0);
}

$registry = null;
$registryCfg = (new PlatformConnectionRepository($pdo))->resolveConnections()['harbor'] ?? [];
$registryUrl = rtrim((string)($registryCfg['url'] ?? ''), '/');
$i18n = new I18nService(__DIR__ . '/../lang');
if ($registryUrl !== '') {
    if ((new AppSettingRepository($pdo))->getRegistryType() === 'registry') {
        $registryClient = new Client([
            'base_uri'        => $registryUrl . '/',
            'headers'         => ['Accept' => 'application/json'],
            'connect_timeout' => 5,
            'timeout'         => 15,
            'http_errors'     => false,
        ]);
        $registry = new DockerRegistryProvider(
            $registryClient,
            $i18n,
            (string)($registryCfg['username'] ?? ''),
            (string)($registryCfg['password'] ?? ''),
            null
        );
    } else {
        $harborClient = new Client([
            'base_uri' => $registryUrl,
            'auth'     => [
                $registryCfg['username'] ?? 'admin',
                $registryCfg['password'] ?? '',
            ],
            'headers'         => ['Accept' => 'application/json'],
            'connect_timeout' => 5,
            'timeout'         => 15,
        ]);
        $registry = new HarborProvider(new HarborService($harborClient, $pdo, $i18n, null));
    }
}

if ($registry === null) {
    echo "Skipped: registry is not configured (empty platform connection URL); ci_pipeline_artifacts was not cleaned.\n";
    exit(0);
}

$lockName  = 'tag-cleanup';
$lockToken = Database::tryAcquireLock($lockName, 600);
if ($lockToken === null) {
    echo "Skipped: another cleanup instance is running (distributed lock not acquired).\n";
    exit(0);
}

$failed = false;
try {
    $svc  = new PipelineTagService($pdo, $registry);
    $stat = $svc->cleanupStaleTags();
    echo "OK: cleanup complete, deleted {$stat['deleted']} rows"
        . "(checked {$stat['checked']} / registry unreachable skipped {$stat['unreachable']} / empty registry_repository or tag skipped {$stat['unverifiable']})\n";
} catch (\Throwable $e) {
    fwrite(STDERR, "ERROR: cleanup failed: {$e->getMessage()}\n");
    $failed = true;
} finally {
    Database::releaseLock($lockName, $lockToken);
}
exit($failed ? 1 : 0);
