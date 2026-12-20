<?php

/**
 * 离线回填 ci_pipeline_artifacts 缺失 tag CLI
 *
 * 用法：
 *   php cli/backfill-pipeline-tags.php

*   例如每 30 分钟：0,30 * * * * php /path/to/cli/backfill-pipeline-tags.php >> /data/logs/tag-backfill.log 2>&1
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
    $backfillRow = $pdo->query("SELECT value FROM " . AppConfig::TABLE_APP_SETTINGS . " WHERE setting_key = 'backfill_tag_enabled'")->fetch();
    $backfillEnabled = $backfillRow && $backfillRow['value'] === '1';
} catch (\Throwable $e) {
    $backfillEnabled = false;
}
if (!$backfillEnabled) {
    echo "Skipped: image tag log backfill is disabled in admin settings (backfill_tag_enabled=0).\n";
    exit(0);
}

$registry = null;
$regType = (new AppSettingRepository($pdo))->getRegistryType();
$platformKey = $regType === 'registry' ? 'registry' : 'harbor';
$registryCfg = (new PlatformConnectionRepository($pdo))->resolveConnections()[$platformKey] ?? [];
$registryUrl = rtrim((string)($registryCfg['url'] ?? ''), '/');
$i18n = new I18nService(__DIR__ . '/../lang');
if ($registryUrl !== '') {
    if ($regType === 'registry') {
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
    echo "Skipped: registry is not configured (empty platform connection URL); ci_pipeline_artifacts was not backfilled.\n";
    exit(0);
}

$lockName  = 'tag-backfill';
$lockToken = Database::tryAcquireLock($lockName, 600);
if ($lockToken === null) {
    echo "Skipped: another backfill instance is running (distributed lock not acquired).\n";
    exit(0);
}

$failed = false;
try {
    $svc  = new PipelineTagService($pdo, $registry);
    $stat = $svc->backfillTagsFromBuildLog();
    echo "OK: backfill complete, promoted {$stat['promoted']} rows"
        . "(checked {$stat['checked']} / registry unreachable skipped {$stat['unreachable']} / no repository or tag skipped {$stat['unverifiable']} / same tag and digest already present skipped {$stat['skipped']})\n";
} catch (\Throwable $e) {
    fwrite(STDERR, "ERROR: backfill failed: {$e->getMessage()}\n");
    $failed = true;
} finally {
    Database::releaseLock($lockName, $lockToken);
}
exit($failed ? 1 : 0);
