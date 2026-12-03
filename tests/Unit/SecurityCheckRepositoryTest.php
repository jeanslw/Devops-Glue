<?php
declare(strict_types=1);

namespace App\Test\Unit;

use App\Config\AppConfig;
use App\Service\Database;
use App\Service\PipelineIdentity;
use App\Service\SecurityCheckRepository;
use PHPUnit\Framework\TestCase;

/** 审计 tag 投影：canonical pipeline_key 必须优先于历史裸 pipeline_id。 */
final class SecurityCheckRepositoryTest extends TestCase
{
    private \PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        Database::init(['driver' => 'sqlite', 'auto_migrate' => false]);
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE ' . AppConfig::TABLE_SECURITY_CHECKS . ' (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            project TEXT NOT NULL, sha TEXT NOT NULL,
            pipeline_id TEXT DEFAULT "", pipeline_key TEXT DEFAULT "",
            check_type TEXT NOT NULL, state TEXT NOT NULL, context TEXT NOT NULL,
            description TEXT, tag TEXT DEFAULT "", writeback_status TEXT DEFAULT "",
            writeback_message TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP
        )');
    }

    protected function tearDown(): void
    {
        Database::reset();
        parent::tearDown();
    }

    public function testCanonicalPipelineKeyWinsOverLegacyRow(): void
    {
        $insert = $this->pdo->prepare('INSERT INTO ' . AppConfig::TABLE_SECURITY_CHECKS
            . ' (project, sha, pipeline_id, pipeline_key, check_type, state, context, tag, writeback_status)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $insert->execute(['group/app', 'abc', '7', '', 'harbor-scan', 'success', 'harbor-scan', 'legacy-tag', 'success']);
        $canonical = (new PipelineIdentity('gitlab_ci', 'group/app', 7))->storageKey();
        $insert->execute(['group/app', 'abc', '7', $canonical, 'harbor-scan', 'success', 'harbor-scan', 'canonical-tag', 'success']);

        $repo = new SecurityCheckRepository($this->pdo);
        $map = $repo->tagsByPipelineKeys('group/app', ['7'], 'gitlab_ci', 'group/app');
        $this->assertSame('canonical-tag', $map['7']);
    }
}
