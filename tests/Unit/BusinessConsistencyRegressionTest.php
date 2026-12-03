<?php
declare(strict_types=1);

namespace App\Test\Unit;

use App\Config\AppConfig;
use App\Controller\Build\BuildReportController;
use App\Service\AppSettingRepository;
use App\Service\Build\BuildProviderRegistry;
use App\Service\Build\CustomPushBuildProvider;
use App\Service\Database;
use App\Service\Git\ProviderRegistry as GitProviderRegistry;
use App\Service\I18nService;
use App\Service\MappingManager;
use App\Service\OperationLogRepository;
use App\Service\PipelineArtifactService;
use App\Service\SecurityCheckRepository;
use App\Service\Settings;
use App\Service\TransactionManager;
use App\Service\WritebackQueueRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * 业务一致性回归锁定：
 * - Build/Tag 路径统一 canonical resolveMapRow，不再自行遍历 allMaps()
 * - worker 使用严格审计写入，失败时保留队列任务
 * - Registry 未配置/未验证时不写权威 artifact
 */
final class BusinessConsistencyRegressionTest extends TestCase
{
    private static function source(string $rel): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel);
    }

    public function testBuildTagControllersUseCanonicalResolver(): void
    {
        $query = self::source('src/Controller/Build/PipelineQueryController.php');
        $tag = self::source('src/Controller/Build/PipelineTagController.php');

        $this->assertStringContainsString('resolveMapRow($path)', $query);
        $this->assertStringContainsString('resolveMapRow($path)', $tag);
        $this->assertStringNotContainsString('foreach ($this->mapping->allMaps()', $query);
        $this->assertStringNotContainsString('foreach ($this->mapping->allMaps()', $tag);
    }

    public function testWorkerUsesStrictAuditWriteAndKeepsQueueOnFailure(): void
    {
        $src = self::source('cli/writeback-worker.php');
        $this->assertStringContainsString('recordStrict(', $src);
        $this->assertStringContainsString('$writebackStatus = \'failed\'', $src);
        $this->assertStringContainsString('markFailed(', $src);
    }

    public function testRegistrySyncNeverWritesArtifactWithoutVerification(): void
    {
        $src = self::source('src/Service/RegistrySyncService.php');
        $this->assertStringContainsString('$this->registry !== null && $tagVerified', $src);
        $this->assertStringNotContainsString('$this->registry === null || $tagVerified', $src);
    }

    /** @return array<string,array{string}> */
    public static function terminalStatuses(): array
    {
        return ['failed' => ['failed'], 'aborted' => ['aborted']];
    }

    #[DataProvider('terminalStatuses')]
    public function testCustomPushAuditUsesIdentitySnapshotWhenMappingBecomesPending(string $status): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => false]);
        try {
            $pdo = new \PDO('sqlite::memory:');
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
            $pdo->exec('CREATE TABLE ' . AppConfig::TABLE_APP_SETTINGS . ' (setting_key TEXT PRIMARY KEY, value TEXT, updated_at TEXT)');
            $pdo->exec('CREATE TABLE ' . AppConfig::TABLE_JOB_GIT_MAP . ' (job_name TEXT PRIMARY KEY, current_path TEXT, build_provider TEXT, project_id TEXT, status TEXT)');
            $pdo->exec('CREATE TABLE ' . AppConfig::TABLE_CUSTOM_BUILDS . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT, job_name TEXT NOT NULL, pipeline_iid INTEGER NOT NULL,
                ref TEXT, sha TEXT, variables_json TEXT, status TEXT DEFAULT "pending", exit_code INTEGER,
                log_url TEXT, web_url TEXT, triggered_at TEXT, started_at TEXT, finished_at TEXT,
                UNIQUE (job_name, pipeline_iid)
            )');
            $pdo->exec('CREATE TABLE ' . AppConfig::TABLE_SECURITY_CHECKS . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT, project TEXT, sha TEXT, check_type TEXT, state TEXT,
                context TEXT, description TEXT, tag TEXT, writeback_status TEXT, writeback_message TEXT,
                pipeline_id TEXT, pipeline_key TEXT, created_at TEXT
            )');
            $pdo->prepare('INSERT INTO ' . AppConfig::TABLE_APP_SETTINGS . " (setting_key, value) VALUES ('custom_push_enabled', '1')")->execute();
            $pdo->prepare('INSERT INTO ' . AppConfig::TABLE_JOB_GIT_MAP . ' (job_name, current_path, build_provider, project_id, status) VALUES (?, ?, ?, ?, ?)')
                ->execute(['jobA', 'group/app', AppConfig::PROVIDER_CUSTOM_PUSH, null, AppConfig::STATUS_ACTIVE]);

            $i18n = new I18nService(dirname(__DIR__, 2) . '/lang');
            $buildRegistry = new BuildProviderRegistry();
            $buildRegistry->register(AppConfig::PROVIDER_CUSTOM_PUSH, static function () use ($pdo, $i18n): CustomPushBuildProvider {
                return new class($pdo, $i18n) extends CustomPushBuildProvider {
                    public function __construct(private \PDO $mappingPdo, I18nService $i18n)
                    {
                        parent::__construct([], $mappingPdo, $i18n);
                    }

                    public function report(string $jobName, array $body): array
                    {
                        $result = parent::report($jobName, $body);
                        if (!empty($result['success'])) {
                            $this->mappingPdo->prepare("UPDATE ci_job_git_map SET status = 'pending' WHERE job_name = ?")
                                ->execute([$jobName]);
                        }
                        return $result;
                    }
                };
            });
            $controller = new BuildReportController(
                $i18n,
                new Settings([]),
                new MappingManager(new AppSettingRepository($pdo), $pdo),
                new OperationLogRepository($pdo),
                $buildRegistry,
                new GitProviderRegistry(),
                null,
                new PipelineArtifactService($pdo),
                new SecurityCheckRepository($pdo),
                new TransactionManager($pdo),
                new WritebackQueueRepository($pdo)
            );
            $request = (new ServerRequestFactory())
                ->createServerRequest('POST', '/api/build/jobA/report')
                ->withAttribute('currentUser', 'tester')
                ->withAttribute('currentRole', AppConfig::ROLE_SUPER_ADMIN)
                ->withParsedBody([
                    'pipeline_iid' => 77,
                    'status' => $status,
                    'finished_at' => '2026-12-04T02:00:00Z',
                    'sha' => 'abc123',
                ]);

            $response = $controller->report($request, (new ResponseFactory())->createResponse(), ['path' => 'jobA']);

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM ' . AppConfig::TABLE_CUSTOM_BUILDS)->fetchColumn());
            $this->assertSame('pending', $pdo->query('SELECT status FROM ' . AppConfig::TABLE_JOB_GIT_MAP)->fetchColumn());
            $audit = $pdo->query('SELECT state, pipeline_id, pipeline_key FROM ' . AppConfig::TABLE_SECURITY_CHECKS)->fetch();
            $this->assertIsArray($audit);
            $this->assertSame('failed', $audit['state']);
            $this->assertSame('77', (string) $audit['pipeline_id']);
            $this->assertSame('custom_push:jobA:77', $audit['pipeline_key']);
        } finally {
            Database::reset();
        }
    }
}
