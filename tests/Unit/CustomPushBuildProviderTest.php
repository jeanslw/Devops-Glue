<?php
declare(strict_types=1);

namespace App\Test\Unit;

use App\Config\AppConfig;
use App\Service\Build\CustomPushBuildProvider;
use App\Service\Database;
use PHPUnit\Framework\TestCase;

/**
 * 自定义推送式 CI（custom_push）Build Provider 单元测试
 *
 * 覆盖：
 *   - getName()（默认 / 自定义注册名）
 *   - report()（创建终态记录 / 缺 pipeline_iid / 非法 status / 缺 finished_at / 控制字段隔离 /
 *     重复覆盖保住 id / exit_code=0 落库 / started_at 可选）
 *   - trigger()（不支持主动触发，返回 success=false）
 *   - findByIid() / getPipelines() / getJobs()
 *   - getJobTrace()（无 log_url 时兜底文案，不发起网络请求）
 *   - getVariables()（string / array 两种参数定义）
 *   - retry / cancel / setCommitStatus / getBranches（不支持或委托降级）
 *
 * 依赖 SQLite 内存库（自定义建 ci_custom_builds 表），不触网。
 *
 * 运行：vendor/bin/phpunit tests/Unit/CustomPushBuildProviderTest.php
 */
class CustomPushBuildProviderTest extends TestCase
{
    private \PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        
        Database::init(['driver' => 'sqlite', 'auto_migrate' => false]);

        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);

        $this->pdo->exec('CREATE TABLE ' . AppConfig::TABLE_CUSTOM_BUILDS . ' (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            job_name TEXT NOT NULL,
            pipeline_iid INTEGER NOT NULL,
            ref TEXT,
            sha TEXT,
            variables_json TEXT,
            status TEXT DEFAULT "pending",
            exit_code INTEGER,
            log_url TEXT,
            web_url TEXT,
            triggered_at TEXT,
            started_at TEXT,
            finished_at TEXT,
            UNIQUE (job_name, pipeline_iid)
        )');
    }

    protected function tearDown(): void
    {
        Database::reset();
        parent::tearDown();
    }

    private function makeProvider(array $config = []): CustomPushBuildProvider
    {
        // 默认给一份覆盖各拒绝用例 host 的白名单：白名单 fail-closed 后若留空，
        // 所有用例都会在白名单阶段被拒，看似通过实则根本没测到 isSafeIp/IPv6 校验。
        $defaults = ['log_url_allowed_hosts' => [
            '127.0.0.1', '169.254.169.254', '[fc00::1]', 'logs.example.com',
        ]];
        return new CustomPushBuildProvider(
            array_merge($defaults, $config),
            $this->pdo,
            new \App\Service\I18nService(__DIR__ . '/../../lang')
        );
    }

    // ── getName ──

    public function testGetNameDefaultsToCustomPush(): void
    {
        $this->assertSame(AppConfig::PROVIDER_CUSTOM_PUSH, $this->makeProvider()->getName());
    }

    public function testGetNameUsesConfiguredName(): void
    {
        $this->assertSame('my_ci', $this->makeProvider(['name' => 'my_ci'])->getName());
    }

    // ── trigger（不支持主动触发） ──

    public function testTriggerReturnsUnsupported(): void
    {
        $result = $this->makeProvider()->trigger('jobA', 'main', ['pipeline_iid' => 1]);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('report', $result['message']);
    }

    // ── report ──

    public function testReportRequiresPipelineIid(): void
    {
        $result = $this->makeProvider()->report('jobA', ['status' => 'success', 'finished_at' => '2026-08-18 10:00:00']);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('pipeline_iid', $result['message']);
    }

    public function testReportRejectsInvalidStatus(): void
    {
        $result = $this->makeProvider()->report('jobA', [
            'pipeline_iid' => 10,
            'status'       => 'running',
            'finished_at'  => '2026-08-18 10:00:00',
        ]);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('status', $result['message']);
    }

    public function testReportRequiresFinishedAt(): void
    {
        $result = $this->makeProvider()->report('jobA', [
            'pipeline_iid' => 10,
            'status'       => 'success',
        ]);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('finished_at', $result['message']);
    }

    public function testReportCreatesTerminalRecord(): void
    {
        $result = $this->makeProvider()->report('jobA', [
            'pipeline_iid' => 10,
            'status'       => 'success',
            'finished_at'  => '2026-08-18 10:05:30',
            'started_at'   => '2026-08-18 10:00:00',
            'ref'          => 'main',
            'sha'          => 'abc1234567',
            'log_url'      => 'http://logs.example/10',
            'web_url'      => 'http://ci.example/10',
            'exit_code'    => 0,
            'zone'         => 'az1',       
        ]);

        $this->assertTrue($result['success']);
        $this->assertEquals(10, $result['pipeline_iid']);
        $this->assertEquals('created', $result['action']);

        $row = $this->pdo->query('SELECT * FROM ' . AppConfig::TABLE_CUSTOM_BUILDS . ' WHERE job_name = "jobA"')->fetch();
        $this->assertNotFalse($row);
        $this->assertEquals('success', $row['status']);
        $this->assertEquals('2026-08-18 10:05:30', $row['finished_at']);
        $this->assertEquals('2026-08-18 10:00:00', $row['started_at']);
        $this->assertEquals('main', $row['ref']);
        $this->assertEquals('abc1234567', $row['sha']);
        $this->assertNotNull($row['triggered_at']);
        
        $this->assertNotNull($row['exit_code']);
        $this->assertSame(0, (int) $row['exit_code']);
        
        $vars = json_decode($row['variables_json'], true);
        $this->assertSame(['zone' => 'az1'], $vars);
    }

    public function testReportStartedAtIsOptional(): void
    {
        $result = $this->makeProvider()->report('jobA', [
            'pipeline_iid' => 11,
            'status'       => 'failed',
            'finished_at'  => '2026-08-18 10:05:30',
        ]);
        $this->assertTrue($result['success']);

        $row = $this->pdo->query('SELECT * FROM ' . AppConfig::TABLE_CUSTOM_BUILDS . ' WHERE job_name = "jobA" AND pipeline_iid = 11')->fetch();
        $this->assertEquals('failed', $row['status']);
        $this->assertNull($row['started_at']);
    }

    public function testReportOverwritesPreservingId(): void
    {
        $provider = $this->makeProvider();
        $first = $provider->report('jobA', [
            'pipeline_iid' => 30,
            'status'       => 'failed',
            'finished_at'  => '2026-08-18 10:05:30',
            'sha'          => 'oldsha123',
        ]);
        $before = $provider->findByIid('jobA', 30);
        $beforeId = (int) $before['id'];

        
        $second = $provider->report('jobA', [
            'pipeline_iid' => 30,
            'status'       => 'success',
            'finished_at'  => '2026-08-18 10:10:00',
            'sha'          => 'newsha456',
        ]);

        $this->assertTrue($first['success']);
        $this->assertEquals('created', $first['action']);
        $this->assertTrue($second['success']);
        $this->assertEquals('updated', $second['action']);
        $this->assertEquals($beforeId, $second['pipeline_id']);

        $row = $this->pdo->query('SELECT * FROM ' . AppConfig::TABLE_CUSTOM_BUILDS . ' WHERE job_name = "jobA" AND pipeline_iid = 30')->fetch();
        $this->assertEquals($beforeId, (int) $row['id']);
        $this->assertEquals('success', $row['status']);
        $this->assertEquals('newsha456', $row['sha']);
        $this->assertEquals('2026-08-18 10:10:00', $row['finished_at']);
    }

    public function testReportOverwritePreservesUnprovidedFields(): void
    {
        $provider = $this->makeProvider();
        
        $provider->report('jobA', [
            'pipeline_iid' => 35,
            'status'       => 'failed',
            'finished_at'  => '2026-08-18 10:05:30',
            'ref'          => 'main',
            'sha'          => 'abc1234567',
            'log_url'      => 'http://logs.example/35',
            'web_url'      => 'http://ci.example/35',
            'started_at'   => '2026-08-18 10:00:00',
            'zone'         => 'az1',
        ]);

        
        $second = $provider->report('jobA', [
            'pipeline_iid' => 35,
            'status'       => 'aborted',
            'finished_at'  => '2026-08-18 10:20:00',
        ]);
        $this->assertTrue($second['success']);
        $this->assertEquals('updated', $second['action']);

        $row = $this->pdo->query('SELECT * FROM ' . AppConfig::TABLE_CUSTOM_BUILDS . ' WHERE job_name = "jobA" AND pipeline_iid = 35')->fetch();
        $this->assertEquals('aborted', $row['status']);
        $this->assertEquals('2026-08-18 10:20:00', $row['finished_at']);
        
        $this->assertEquals('main', $row['ref']);
        $this->assertEquals('abc1234567', $row['sha']);
        $this->assertEquals('http://logs.example/35', $row['log_url']);
        $this->assertEquals('http://ci.example/35', $row['web_url']);
        $this->assertEquals('2026-08-18 10:00:00', $row['started_at']);
        
        $vars = json_decode($row['variables_json'], true);
        $this->assertSame(['zone' => 'az1'], $vars);
    }

    public function testReportIgnoresOlderEvent(): void
    {
        $provider = $this->makeProvider();
        $provider->report('jobA', [
            'pipeline_iid' => 51,
            'status'       => 'success',
            'finished_at'  => '2026-08-18 10:10:00',
            'sha'          => 'newsha',
        ]);

        $stale = $provider->report('jobA', [
            'pipeline_iid' => 51,
            'status'       => 'success',
            'finished_at'  => '2026-08-18 10:09:00',
            'sha'          => 'oldsha',
        ]);

        $this->assertTrue($stale['success']);
        $this->assertSame('ignored_stale', $stale['action']);
        $row = $provider->findByIid('jobA', 51);
        $this->assertSame('newsha', $row['sha']);
        $this->assertSame('success', $row['status']);
    }

    public function testReportRejectsDowngradeFromSuccess(): void
    {
        $provider = $this->makeProvider();
        $provider->report('jobA', [
            'pipeline_iid' => 50,
            'status'       => 'success',
            'finished_at'  => '2026-08-18 10:05:30',
        ]);

        
        $late = $provider->report('jobA', [
            'pipeline_iid' => 50,
            'status'       => 'failed',
            'finished_at'  => '2026-08-18 10:06:00',
        ]);
        $this->assertFalse($late['success']);
        $this->assertSame('success', $provider->findByIid('jobA', 50)['status']);

        
        $lateAbort = $provider->report('jobA', [
            'pipeline_iid' => 50,
            'status'       => 'aborted',
            'finished_at'  => '2026-08-18 10:07:00',
        ]);
        $this->assertFalse($lateAbort['success']);
        $this->assertSame('success', $provider->findByIid('jobA', 50)['status']);
    }

    // ── findByIid ──

    public function testFindByIidReturnsNullWhenMissing(): void
    {
        $this->assertNull($this->makeProvider()->findByIid('jobA', 999));
    }

    public function testFindByIidReturnsRecord(): void
    {
        $provider = $this->makeProvider();
        $provider->report('jobA', ['pipeline_iid' => 40, 'status' => 'success', 'finished_at' => '2026-08-18 10:05:30']);

        $row = $provider->findByIid('jobA', 40);
        $this->assertIsArray($row);
        $this->assertEquals('jobA', $row['job_name']);
        $this->assertEquals(40, $row['pipeline_iid']);
    }

    // ── getPipelines / getJobs ──

    public function testGetPipelinesReturnsEmptyWhenNoRecords(): void
    {
        $this->assertSame([], $this->makeProvider()->getPipelines('jobA'));
    }

    public function testGetPipelinesMapsShapeAndOrdersDesc(): void
    {
        $provider = $this->makeProvider();
        $provider->report('jobA', ['pipeline_iid' => 1, 'status' => 'failed',  'finished_at' => '2026-08-18 10:01:00', 'sha' => 's1']);
        $provider->report('jobA', ['pipeline_iid' => 2, 'status' => 'success', 'finished_at' => '2026-08-18 10:02:00', 'sha' => 's2']);

        $pipes = $provider->getPipelines('jobA');
        $this->assertCount(2, $pipes);
        
        $this->assertEquals(2, $pipes[0]['iid']);
        $this->assertEquals('success', $pipes[0]['status']);
        $this->assertArrayHasKey('created_at', $pipes[0]);
        $this->assertArrayHasKey('updated_at', $pipes[0]);
        
        $this->assertEquals('2026-08-18 10:02:00', $pipes[0]['updated_at']);
    }

    public function testGetJobsReturnsSingleBuildJob(): void
    {
        $provider = $this->makeProvider();
        $provider->report('jobA', ['pipeline_iid' => 80, 'status' => 'success', 'finished_at' => '2026-08-18 10:05:30']);
        $row = $provider->findByIid('jobA', 80);
        $id  = (int)$row['id'];

        $jobs = $provider->getJobs('jobA', $id);
        $this->assertCount(1, $jobs);
        $this->assertEquals('success', $jobs[0]['status']);
        $this->assertEquals('build', $jobs[0]['name']);
    }

    // ── getJobTrace ──

    public function testGetJobTraceWithoutLogUrlReturnsFallback(): void
    {
        $provider = $this->makeProvider();
        $provider->report('jobA', ['pipeline_iid' => 90, 'status' => 'success', 'finished_at' => '2026-08-18 10:05:30']);
        $row = $provider->findByIid('jobA', 90);
        $id  = (int)$row['id'];

        $trace = $provider->getJobTrace('jobA', $id);
        $this->assertStringContainsString('No build log', $trace);
    }

    public function testGetJobTraceRejectsLoopbackUrl(): void
    {
        $provider = $this->makeProvider();
        $provider->report('jobA', [
            'pipeline_iid' => 91, 'status' => 'success', 'finished_at' => '2026-08-18 10:05:30',
            'log_url' => 'http://127.0.0.1/admin',
        ]);
        $id = (int) $provider->findByIid('jobA', 91)['id'];

        $this->assertStringContainsString('Invalid log URL', $provider->getJobTrace('jobA', $id));
    }

    public function testGetJobTraceRejectsCloudMetadataUrl(): void
    {
        $provider = $this->makeProvider();
        $provider->report('jobA', [
            'pipeline_iid' => 92, 'status' => 'success', 'finished_at' => '2026-08-18 10:05:30',
            'log_url' => 'http://169.254.169.254/latest/meta-data/iam/security-credentials/',
        ]);
        $id = (int) $provider->findByIid('jobA', 92)['id'];

        $this->assertStringContainsString('Invalid log URL', $provider->getJobTrace('jobA', $id));
    }

    public function testGetJobTraceRejectsNonHttpScheme(): void
    {
        $provider = $this->makeProvider();
        $provider->report('jobA', [
            'pipeline_iid' => 93, 'status' => 'success', 'finished_at' => '2026-08-18 10:05:30',
            'log_url' => 'file:///etc/passwd',
        ]);
        $id = (int) $provider->findByIid('jobA', 93)['id'];

        $this->assertStringContainsString('Invalid log URL', $provider->getJobTrace('jobA', $id));
    }

    public function testGetJobTraceRejectsHostOutsideAllowlist(): void
    {
        $provider = $this->makeProvider(['log_url_allowed_hosts' => ['logs.example.com']]);
        $provider->report('jobA', [
            'pipeline_iid' => 94, 'status' => 'success', 'finished_at' => '2026-08-18 10:05:30',
            'log_url' => 'http://evil.example.com/build.log',
        ]);
        $id = (int) $provider->findByIid('jobA', 94)['id'];

        $this->assertStringContainsString('Invalid log URL', $provider->getJobTrace('jobA', $id));
    }

    public function testGetJobTraceRejectsUniqueLocalIpv6(): void
    {
        // ULA fc00::/7（含 fc00::/8 与 fd00::/8）按不可信地址拒绝，防止绕过 SSRF 防护
        $provider = $this->makeProvider();
        $provider->report('jobA', [
            'pipeline_iid' => 95, 'status' => 'success', 'finished_at' => '2026-08-18 10:05:30',
            'log_url' => 'http://[fc00::1]/build.log',
        ]);
        $id = (int) $provider->findByIid('jobA', 95)['id'];

        $this->assertStringContainsString('Invalid log URL', $provider->getJobTrace('jobA', $id));
    }

    /** 白名单未配置（空）时 fail-closed：不发起任何请求，直接返回不合法文案。 */
    public function testGetJobTraceRejectsWhenAllowlistEmpty(): void
    {
        $provider = $this->makeProvider(['log_url_allowed_hosts' => []]);
        $provider->report('jobA', [
            'pipeline_iid' => 96, 'status' => 'success', 'finished_at' => '2026-08-18 10:05:30',
            'log_url' => 'http://logs.example.com/build.log',
        ]);
        $id = (int) $provider->findByIid('jobA', 96)['id'];

        $this->assertStringContainsString('Invalid log URL', $provider->getJobTrace('jobA', $id));
    }

    /** RFC1918 字面量不在白名单时拒绝（内网 CI 必须显式列入白名单才可拉取）。 */
    public function testGetJobTraceRejectsPrivateIpOutsideAllowlist(): void
    {
        $provider = $this->makeProvider(['log_url_allowed_hosts' => ['logs.example.com']]);
        $provider->report('jobA', [
            'pipeline_iid' => 97, 'status' => 'success', 'finished_at' => '2026-08-18 10:05:30',
            'log_url' => 'http://10.1.2.3/build.log',
        ]);
        $id = (int) $provider->findByIid('jobA', 97)['id'];

        $this->assertStringContainsString('Invalid log URL', $provider->getJobTrace('jobA', $id));
    }

    /**
     * curl 选项必须用 CURLOPT_* 整数常量作键。字符串键 'resolve' 会被
     * Guzzle CurlFactory::applyCurlOptions 判为非法选项并抛异常，日志拉取 100% 失败。
     */
    public function testCurlResolveOptionUsesIntegerConstant(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../src/Service/Build/CustomPushBuildProvider.php');
        $this->assertIsInt(\CURLOPT_RESOLVE, 'CURLOPT_RESOLVE 必须是整数常量');
        $this->assertStringContainsString('[\CURLOPT_RESOLVE => $resolve]', $source);
        $this->assertStringNotContainsString("'resolve' =>", $source, '不得回退成字符串键');
    }

    // ── getVariables ──

    public function testGetVariablesEmptyByDefault(): void
    {
        $this->assertSame([], $this->makeProvider()->getVariables('jobA'));
    }

    public function testGetVariablesMapsStringAndArrayDefinitions(): void
    {
        $provider = $this->makeProvider([
            'variables' => [
                'zone'     => 'az1',                              
                'branches' => ['type' => 'choice', 'choices' => ['master', 'dev'], 'description' => '分支'],
            ],
        ]);

        $vars = $provider->getVariables('jobA');
        $byKey = [];
        foreach ($vars as $v) $byKey[$v['key']] = $v;

        $this->assertArrayHasKey('zone', $byKey);
        $this->assertEquals('string', $byKey['zone']['type']);
        $this->assertEquals('az1', $byKey['zone']['defaultValue']);

        $this->assertArrayHasKey('branches', $byKey);
        $this->assertEquals('choice', $byKey['branches']['type']);
        $this->assertEquals(['master', 'dev'], $byKey['branches']['choices']);
    }

    // ── 不支持的操作 ──

    public function testRetryAndCancelAreNotSupported(): void
    {
        $provider = $this->makeProvider();
        $this->assertFalse($provider->retry('jobA', 1)['success']);
        $this->assertFalse($provider->cancel('jobA', 1)['success']);
    }

    public function testSetCommitStatusIsNotSupported(): void
    {
        $result = $this->makeProvider()->setCommitStatus('jobA', 'sha123', 'success', 'harbor-scan', 'x');
        $this->assertFalse($result['success']);
    }

    public function testGetBranchesReturnsEmptyWithoutGitService(): void
    {
        $this->assertSame([], $this->makeProvider()->getBranches('jobA'));
    }
}
