<?php
declare(strict_types=1);

namespace App\Test\Integration;

use App\Config\AppConfig;
use App\Service\Database;
use App\Service\PipelineArtifactService;
use App\Service\PipelineIdentity;
use PHPUnit\Framework\TestCase;

/**
 * MySQL 双连接并发回归（需要真实 MySQL 服务）。
 *
 * 启用方式：
 *   DG_TEST_MYSQL_DSN='mysql:host=127.0.0.1;dbname=devops_glue_test;charset=utf8mb4'
 *   DG_TEST_MYSQL_USER=root DG_TEST_MYSQL_PASS=... vendor/bin/phpunit tests/Integration/MysqlArtifactConcurrencyTest.php
 *
 * 先落一条旧事件，再用两个事务屏障让两个写入者都基于旧快照进入 UPDATE，
 * 由条件 UPDATE 裁决胜负；不覆盖初始 INSERT IGNORE 竞态路径。
 */
final class MysqlArtifactConcurrencyTest extends TestCase
{
    private ?\PDO $pdoA = null;
    private ?\PDO $pdoB = null;
    private string $projectId;

    protected function setUp(): void
    {
        parent::setUp();
        $dsn = getenv('DG_TEST_MYSQL_DSN') ?: '';
        if ($dsn === '') {
            $this->markTestSkipped('设置 DG_TEST_MYSQL_DSN 后运行 MySQL 并发回归');
        }
        Database::init(['driver' => 'mysql', 'auto_migrate' => false]);
        $user = getenv('DG_TEST_MYSQL_USER') ?: 'root';
        $pass = getenv('DG_TEST_MYSQL_PASS') ?: '';
        $this->pdoA = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->pdoB = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->projectId = 'dg-test-' . bin2hex(random_bytes(6));
        $this->pdoA->exec('CREATE TABLE IF NOT EXISTS ' . AppConfig::TABLE_PIPELINE_ARTIFACTS . ' (
            id INT AUTO_INCREMENT PRIMARY KEY,
            provider VARCHAR(255) NOT NULL,
            project_id VARCHAR(255) NOT NULL,
            pipeline_iid INT NOT NULL,
            project_key VARCHAR(255) NOT NULL,
            repository TEXT NOT NULL,
            tag VARCHAR(255) NOT NULL,
            digest VARCHAR(255) DEFAULT NULL,
            status VARCHAR(255) DEFAULT "",
            source_updated_at DATETIME DEFAULT NULL,
            created_at DATETIME DEFAULT (UTC_TIMESTAMP()),
            updated_at DATETIME DEFAULT (UTC_TIMESTAMP()),
            UNIQUE KEY uniq_pipeline_artifact (provider, project_id, pipeline_iid)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $this->pdoA->prepare('DELETE FROM ' . AppConfig::TABLE_PIPELINE_ARTIFACTS . ' WHERE project_id = ?')->execute([$this->projectId]);
    }

    protected function tearDown(): void
    {
        if ($this->pdoA !== null) {
            try {
                $this->pdoA->prepare('DELETE FROM ' . AppConfig::TABLE_PIPELINE_ARTIFACTS . ' WHERE project_id = ?')->execute([$this->projectId]);
            } catch (\Throwable $e) {
            }
        }
        $this->pdoA = null;
        $this->pdoB = null;
        Database::reset();
        parent::tearDown();
    }

    public function testOlderEventCannotOverwriteNewerOne(): void
    {
        $id = new PipelineIdentity('jenkins', $this->projectId, 77);
        $a = new PipelineArtifactService($this->pdoA);
        $b = new PipelineArtifactService($this->pdoB);

        // 先落一条旧事件，确保两个连接都进入 UPDATE 分支而不是 INSERT IGNORE 冲突分支。
        $a->record($id, $this->projectId, 'old-seed', 'repo/app', 'success', '2026-11-03 10:00:00');

        $this->pdoA->beginTransaction();
        $this->pdoB->beginTransaction();
        // 屏障：两个连接都在写入前读取同一旧状态
        $this->assertSame('old-seed', $a->find($id)['tag']);
        $this->assertSame('old-seed', $b->find($id)['tag']);

        // A 先提交新事件
        $newer = $a->record($id, $this->projectId, 'new', 'repo/app', 'success', '2026-11-03 10:10:00');
        $this->pdoA->commit();
        $this->assertTrue($newer['written']);

        // B 基于自己的快照提交旧事件：条件 UPDATE 必须拒绝
        $older = $b->record($id, $this->projectId, 'old', 'repo/app', 'failed', '2026-11-03 10:05:00');
        $this->pdoB->commit();
        $this->assertFalse($older['written']);
        $this->assertSame('ignored', $older['outcome']);

        $row = $a->find($id);
        $this->assertSame('new', $row['tag']);
        $this->assertSame('2026-11-03 10:10:00', $row['source_updated_at']);
    }

    public function testDigestChangeKeepsNewerSourceTime(): void
    {
        $id = new PipelineIdentity('jenkins', $this->projectId, 78);
        $a = new PipelineArtifactService($this->pdoA);
        $a->record($id, $this->projectId, 'v1', 'repo/app', 'success', '2026-11-03 12:00:00', null, 'sha256:aaa');
        $result = $a->record($id, $this->projectId, 'v1', 'repo/app', 'success', '2026-11-03 11:00:00', null, 'sha256:bbb');

        $this->assertTrue($result['written']);
        $row = $a->find($id);
        $this->assertSame('sha256:bbb', $row['digest']);
        $this->assertSame('2026-11-03 12:00:00', $row['source_updated_at']);
    }
}
