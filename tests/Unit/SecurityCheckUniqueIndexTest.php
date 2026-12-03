<?php
declare(strict_types=1);

namespace App\Test\Unit;

use App\Config\AppConfig;
use App\Service\DataRepairer;
use App\Service\Database;
use PHPUnit\Framework\TestCase;

/** 安全审计唯一键迁移：旧 4 列索引应升级为含 Pipeline 维度的新索引。 */
final class SecurityCheckUniqueIndexTest extends TestCase
{
    private \PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        Database::init(['driver' => 'sqlite', 'auto_migrate' => false]);
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $this->pdo->exec('CREATE TABLE ' . AppConfig::TABLE_SECURITY_CHECKS . ' (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            project TEXT NOT NULL,
            sha TEXT NOT NULL,
            pipeline_id TEXT DEFAULT "",
            pipeline_key TEXT DEFAULT "",
            check_type TEXT NOT NULL,
            state TEXT NOT NULL,
            context TEXT NOT NULL,
            description TEXT,
            tag TEXT DEFAULT "",
            writeback_status TEXT DEFAULT "",
            writeback_message TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        )');
    }

    protected function tearDown(): void
    {
        Database::reset();
        parent::tearDown();
    }

    private function insert(string $pipelineId, string $pipelineKey, string $tag): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO ' . AppConfig::TABLE_SECURITY_CHECKS
            . ' (project, sha, pipeline_id, pipeline_key, check_type, state, context, tag)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute(['group/app', 'abc', $pipelineId, $pipelineKey, 'harbor-scan', 'success', 'harbor-scan', $tag]);
    }

    /** @return list<string> */
    private function uniqueIndexColumns(): array
    {
        $rows = $this->pdo->query('PRAGMA index_info(uniq_security_check)')->fetchAll();
        return array_column($rows, 'name');
    }

    public function testMigrationReplacesLegacyIndexWithPipelineAwareIndex(): void
    {
        $this->pdo->exec('CREATE UNIQUE INDEX uniq_security_check ON '
            . AppConfig::TABLE_SECURITY_CHECKS . ' (project, sha, check_type, context)');
        $this->insert('10', 'gitlab:123:10', 'v10');
        $this->assertSame(['project', 'sha', 'check_type', 'context'], $this->uniqueIndexColumns());

        (new DataRepairer($this->pdo, 'sqlite'))->migrateSecurityChecksUniqueIndex();

        $this->assertSame(
            ['project', 'sha', 'check_type', 'context', 'pipeline_key'],
            $this->uniqueIndexColumns()
        );

        // 新唯一键含 pipeline_key：同 SHA/context 不同 Pipeline 可共存
        $this->insert('10', 'jenkins:job:10', 'j10');
        $this->assertSame(2, (int)$this->pdo->query('SELECT COUNT(*) FROM ' . AppConfig::TABLE_SECURITY_CHECKS)->fetchColumn());
    }
}
