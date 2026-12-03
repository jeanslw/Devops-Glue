<?php

declare(strict_types=1);

namespace App\Test\Unit;

use App\Config\AppConfig;
use App\Service\Database;
use App\Service\PipelineArtifactService;
use App\Service\PipelineIdentity;
use PHPUnit\Framework\TestCase;

class PipelineArtifactServiceTest extends TestCase
{
    private \PDO $pdo;
    private PipelineArtifactService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Database::init(['driver' => 'sqlite', 'auto_migrate' => false]);
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $this->pdo->exec('CREATE TABLE ' . AppConfig::TABLE_PIPELINE_ARTIFACTS . ' (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            provider TEXT NOT NULL,
            project_id TEXT NOT NULL,
            pipeline_iid INTEGER NOT NULL,
            project_key TEXT NOT NULL,
            repository TEXT NOT NULL,
            tag TEXT NOT NULL,
            digest TEXT DEFAULT NULL,
            status TEXT DEFAULT "",
            source_updated_at TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (provider, project_id, pipeline_iid)
        )');
        $this->service = new PipelineArtifactService($this->pdo);
    }

    protected function tearDown(): void
    {
        Database::reset();
        parent::tearDown();
    }

    public function testCanonicalIdentityIsUnique(): void
    {
        $id = new PipelineIdentity('gitlab_ci', '123', 7);
        $this->assertSame('gitlab_ci:123:7', $id->key());

        $this->service->record($id, 'group/app', 'v1', 'repo/app', 'success', '2026-08-22 10:00:00', '2026-08-22 10:00:00');
        $this->service->record($id, 'group/app', 'v1.1', 'repo/app', 'success', '2026-08-22 10:01:00', '2026-08-22 10:01:00');

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . AppConfig::TABLE_PIPELINE_ARTIFACTS)->fetchColumn());
        $row = $this->service->find($id);
        $this->assertSame('v1.1', $row['tag']);
    }

    public function testOlderSourceEventCannotOverwriteNewerArtifact(): void
    {
        $id = new PipelineIdentity('custom_push', 'jobA', 20);
        $this->service->record($id, 'jobA', 'new', 'repo/app', 'success', '2026-08-22 10:10:00', '2026-08-22 10:10:00');
        $result = $this->service->record($id, 'jobA', 'old', 'repo/app', 'failed', '2026-08-22 10:09:00', '2026-08-22 10:09:00');

        $this->assertFalse($result['written']);
        $this->assertTrue($result['ignored']);
        $row = $this->service->find($id);
        $this->assertSame('new', $row['tag']);
        $this->assertSame('success', $row['status']);
    }

    public function testDifferentProvidersMayShareSameProjectAndPipelineNumber(): void
    {
        $this->service->record(new PipelineIdentity('jenkins', 'jobA', 1), 'jobA', 'j1', 'repo/app', 'success');
        $this->service->record(new PipelineIdentity('gitlab_ci', '123', 1), 'jobA', 'g1', 'repo/app', 'success');

        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . AppConfig::TABLE_PIPELINE_ARTIFACTS)->fetchColumn());
    }

    public function testTagIndexKeepsNewestRecordAcrossProviders(): void
    {
        $this->service->record(
            new PipelineIdentity('jenkins', 'jobA', 1), 'jobA', 'old', 'repo/app', 'success',
            null, '2026-11-03 10:00:00'
        );
        $this->service->record(
            new PipelineIdentity('gitlab_ci', '123', 1), 'jobA', 'new', 'repo/app', 'success',
            null, '2026-11-03 11:00:00'
        );

        $index = $this->service->tagIndex();

        $this->assertSame('new', $index['jobA']['1']['tag']);
    }

    public function testTagIndexUsesLatestIdWhenCreatedAtMatches(): void
    {
        $createdAt = '2026-11-03 10:00:00';
        $this->service->record(new PipelineIdentity('jenkins', 'jobA', 1), 'jobA', 'old', 'repo/app', 'success', null, $createdAt);
        $this->service->record(new PipelineIdentity('gitlab_ci', '123', 1), 'jobA', 'new', 'repo/app', 'success', null, $createdAt);

        $index = $this->service->tagIndex();

        $this->assertSame('new', $index['jobA']['1']['tag']);
    }

    public function testRecordStoresDigest(): void
    {
        $id = new PipelineIdentity('gitlab_ci', '9', 3);
        $this->service->record(
            $id, 'group/app', 'v2', 'repo/app', 'success',
            '2026-11-03 10:00:00', '2026-11-03 10:00:00',
            'sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'
        );
        $row = $this->service->find($id);
        $this->assertSame(
            'sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            $row['digest']
        );
    }

    public function testEmptyDigestDoesNotWipeExisting(): void
    {
        $id = new PipelineIdentity('jenkins', 'jobB', 5);
        $this->service->record(
            $id, 'jobB', 'v1', 'repo/app', 'success',
            '2026-11-03 11:00:00', '2026-11-03 11:00:00',
            'sha256:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'
        );
        $this->service->record(
            $id, 'jobB', 'v1', 'repo/app', 'success',
            '2026-11-03 11:01:00', '2026-11-03 11:01:00',
            null
        );
        $row = $this->service->find($id);
        $this->assertSame(
            'sha256:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
            $row['digest']
        );
    }

    public function testDigestChangeForcesRefreshEvenWhenSourceTimeIsOlder(): void
    {
        $id = new PipelineIdentity('gitlab_ci', '77', 9);
        $this->service->record(
            $id, 'group/app', 'v1', 'repo/app', 'success',
            '2026-11-03 12:00:00', '2026-11-03 12:00:00',
            'sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'
        );
        $result = $this->service->record(
            $id, 'group/app', 'v1', 'repo/app', 'success',
            '2026-11-03 11:59:00', '2026-11-03 11:59:00',
            'sha256:cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc'
        );

        $this->assertTrue($result['written']);
        $row = $this->service->find($id);
        $this->assertSame('sha256:cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc', $row['digest']);
        $this->assertSame('2026-11-03 12:00:00', $row['source_updated_at']);
    }

    public function testConditionalUpdateGuardIsInSql(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Service/PipelineArtifactService.php');
        $this->assertStringContainsString('? >= COALESCE(source_updated_at', $src);
        $this->assertStringContainsString('COALESCE(digest', $src);
        $this->assertStringContainsString('$stmt->rowCount() > 0', $src);
        $this->assertStringNotContainsString("return ['written' => true, 'ignored' => false];\n    }", $src);
    }

    public function testTimezoneAwareSourceTimeIsNormalizedBeforeComparison(): void
    {
        $id = new PipelineIdentity('jenkins', 'tz-job', 1);
        $this->service->record($id, 'tz-job', 'v1', 'repo/app', 'success', '2026-10-23T10:00:00+08:00');
        $row = $this->service->find($id);
        // +08:00 → UTC 02:00:00
        $this->assertSame('2026-10-23 02:00:00', $row['source_updated_at']);

        // 较早的 UTC 事件不能覆盖
        $result = $this->service->record($id, 'tz-job', 'old', 'repo/app', 'failed', '2026-10-23 01:59:00');
        $this->assertFalse($result['written']);
        $this->assertSame('v1', $this->service->find($id)['tag']);
    }

    public function testNaiveUtcTimeDoesNotDependOnPhpDefaultTimezone(): void
    {
        $originalTimezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Shanghai');
        try {
            $id = new PipelineIdentity('jenkins', 'tz-naive', 1);
            $this->service->record($id, 'tz-naive', 'v1', 'repo/app', 'success', '2026-10-23T10:00:00+08:00');

            $result = $this->service->record($id, 'tz-naive', 'v2', 'repo/app', 'success', '2026-10-23 02:01:00');

            $this->assertTrue($result['written'], 'naive UTC 的较新事件不能被默认时区转成旧事件');
            $row = $this->service->find($id);
            $this->assertSame('v2', $row['tag']);
            $this->assertSame('2026-10-23 02:01:00', $row['source_updated_at']);
        } finally {
            date_default_timezone_set($originalTimezone);
        }
    }

    public function testIdempotentRepeatIsDistinguishedFromIgnoredStaleEvent(): void
    {
        $id = new PipelineIdentity('jenkins', 'idempotent', 3);
        $first = $this->service->record($id, 'idempotent', 'v1', 'repo/app', 'success', '2026-11-03 10:00:00');
        $this->assertSame('written', $first['outcome']);
        $this->assertTrue($first['changed']);

        $same = $this->service->record($id, 'idempotent', 'v1', 'repo/app', 'success', '2026-11-03 10:00:00');
        $this->assertTrue($same['written'], '幂等重复写入应保持兼容 written=true');
        $this->assertFalse($same['ignored']);
        $this->assertFalse($same['changed']);
        $this->assertSame('unchanged', $same['outcome']);

        $stale = $this->service->record($id, 'idempotent', 'old', 'repo/app', 'failed', '2026-11-03 09:59:00');
        $this->assertFalse($stale['written']);
        $this->assertTrue($stale['ignored']);
        $this->assertSame('ignored', $stale['outcome']);
        $this->assertSame('v1', $this->service->find($id)['tag']);
    }

    public function testDigestWhitespaceDoesNotBypassMonotonicGuard(): void
    {
        $id = new PipelineIdentity('gitlab_ci', 'trim-digest', 4);
        $this->service->record(
            $id, 'trim-digest', 'v1', 'repo/app', 'success', '2026-11-03 12:00:00', null,
            'sha256:eee '
        );
        $result = $this->service->record(
            $id, 'trim-digest', 'old', 'repo/app', 'failed', '2026-11-03 11:00:00', null,
            'sha256:eee'
        );

        $this->assertFalse($result['written']);
        $this->assertSame('ignored', $result['outcome']);
        $row = $this->service->find($id);
        $this->assertSame('v1', $row['tag']);
        $this->assertSame('2026-11-03 12:00:00', $row['source_updated_at']);
    }

    public function testNullSourceTimeDoesNotClearExistingClock(): void
    {
        $id = new PipelineIdentity('jenkins', 'null-clock', 2);
        $this->service->record($id, 'null-clock', 'v1', 'repo/app', 'success', '2026-11-03 10:00:00');
        $this->service->record(
            $id, 'null-clock', 'v2', 'repo/app', 'success', null, null,
            'sha256:dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd'
        );
        $row = $this->service->find($id);
        $this->assertSame('2026-11-03 10:00:00', $row['source_updated_at']);
        $this->assertSame('v2', $row['tag']);
        $this->assertSame(
            'sha256:dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd',
            $row['digest']
        );
    }
}
