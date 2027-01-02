<?php

declare(strict_types=1);

namespace App\Test\Unit;

use App\Config\AppConfig;
use App\Service\Database;
use PHPUnit\Framework\TestCase;

/**
 * 回归测试：Slim4 重构后 Database::getPdo() 成为死代码，容器直接 new PDO，
 * 建库脚本（不含 INSERT）重建的库因此永远没有种子数据，登录后无 RBAC 权限、
 * 无修改密码功能。
 *
 * 本文件锁住 bootstrap() 入口：必须写入 RBAC 系统角色/权限/角色映射 + 根管理员，
 * 种子缺失时抛异常，不得跳过。
 */
class DatabaseBootstrapTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_ENV['ADMIN_USER'] = 'admin';
        $_ENV['ADMIN_PASSWORD'] = 'secret';
        
        $_ENV['LOG_PATH'] = sys_get_temp_dir() . DIRECTORY_SEPARATOR;
        Database::reset();
    }

    protected function tearDown(): void
    {
        unset($_ENV['ADMIN_USER'], $_ENV['ADMIN_PASSWORD'], $_ENV['LOG_PATH']);
        Database::reset();
        parent::tearDown();
    }

    public function testBootstrapSeedsRbacAndRootAdmin(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);

        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        
        $stmt = $pdo->prepare('SELECT name FROM ' . AppConfig::TABLE_ROLES . ' WHERE name = ?');
        $stmt->execute([AppConfig::ROLE_SUPER_ADMIN]);
        $this->assertNotFalse($stmt->fetch(), 'super_admin 角色应被种子写入');

        
        $descStmt = $pdo->prepare('SELECT description FROM ' . AppConfig::TABLE_ROLES . ' WHERE name = ?');
        $descStmt->execute([AppConfig::ROLE_SUPER_ADMIN]);
        $this->assertSame(AppConfig::DEFAULT_ROLE_DESCRIPTIONS[AppConfig::ROLE_SUPER_ADMIN], $descStmt->fetchColumn(), 'super_admin 描述应被种子写入');

        
        $permCount = (int)$pdo->query('SELECT count(*) FROM ' . AppConfig::TABLE_PERMISSIONS)->fetchColumn();
        $this->assertGreaterThan(0, $permCount, 'permissions 应被种子写入');

        
        $rpCount = (int)$pdo->query(
            'SELECT count(*) FROM ' . AppConfig::TABLE_ROLE_PERMISSIONS . ' rp'
            . ' JOIN ' . AppConfig::TABLE_ROLES . ' r ON r.id = rp.role_id'
            . " WHERE r.name = '" . AppConfig::ROLE_SUPER_ADMIN . "'"
        )->fetchColumn();
        $this->assertEquals(count(AppConfig::DEFAULT_PERMISSIONS), $rpCount, 'super_admin 应映射全部权限');

        
        $stmt = $pdo->prepare('SELECT role FROM ' . AppConfig::TABLE_ADMIN_USERS . ' WHERE username = ?');
        $stmt->execute(['admin']);
        $admin = $stmt->fetch();
        $this->assertNotFalse($admin, '根管理员应被种子写入');
        $this->assertEquals(AppConfig::ROLE_SUPER_ADMIN, $admin['role']);
    }

    public function testBootstrapSeedsViewerAsReadOnlySystemRole(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        
        $stmt = $pdo->prepare('SELECT is_system FROM ' . AppConfig::TABLE_ROLES . ' WHERE name = ?');
        $stmt->execute([AppConfig::ROLE_VIEWER]);
        $row = $stmt->fetch();
        $this->assertNotFalse($row, 'viewer 角色应被种子写入');
        $this->assertEquals(1, (int)$row['is_system'], 'viewer 应为系统内置角色（不可删）');

        
        $descStmt = $pdo->prepare('SELECT description FROM ' . AppConfig::TABLE_ROLES . ' WHERE name = ?');
        $descStmt->execute([AppConfig::ROLE_VIEWER]);
        $this->assertSame(AppConfig::DEFAULT_ROLE_DESCRIPTIONS[AppConfig::ROLE_VIEWER], $descStmt->fetchColumn(), 'viewer 描述应被种子写入');

        
        $keys = $pdo->query(
            'SELECT rp.perm_key FROM ' . AppConfig::TABLE_ROLE_PERMISSIONS . ' rp'
            . ' JOIN ' . AppConfig::TABLE_ROLES . ' r ON r.id = rp.role_id'
            . " WHERE r.name = '" . AppConfig::ROLE_VIEWER . "'"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertEqualsCanonicalizing([
            AppConfig::PERM_CD_APPROVAL_CENTER,
            AppConfig::PERM_CD_BUILD,
            AppConfig::PERM_CD_HISTORY,
            AppConfig::PERM_CD_MONITOR,
            'cd.monitor.app',
            'cd.monitor.system',
            AppConfig::PERM_CI_USERS_LIST,
            AppConfig::PERM_CI_PERMISSIONS_LIST,
            AppConfig::PERM_CI_BUILD_RECORDS,
            AppConfig::PERM_CI_BUILD_RECORDS_PULL,
            AppConfig::PERM_CI_BUILD_RECORDS_PUSH,
            AppConfig::PERM_CI_OPERATION_LOGS,
            AppConfig::PERM_CI_LOGS,
            AppConfig::PERM_CI_DEPLOY_LOGS,
            AppConfig::PERM_CI_API_LOGS,
        ], $keys, 'viewer 应恰好拥有 15 个纯读视图 key（6 CD + 9 CI）');
    }

    public function testBootstrapSkipsSeedWhenSchemaVersionMatches(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        $before = (int)$pdo->query('SELECT count(*) FROM ' . AppConfig::TABLE_PERMISSIONS)->fetchColumn();

        
        $firstKey = array_key_first(AppConfig::DEFAULT_PERMISSIONS);
        $pdo->exec('DELETE FROM ' . AppConfig::TABLE_PERMISSIONS . ' WHERE perm_key = ' . $pdo->quote($firstKey));

        Database::bootstrap($pdo);

        $after = (int)$pdo->query('SELECT count(*) FROM ' . AppConfig::TABLE_PERMISSIONS)->fetchColumn();
        $this->assertSame($before - 1, $after, '同版本重复 bootstrap 不应重新写入种子');
    }

    public function testBootstrapSyncsBuiltinRbacWhenHashMissing(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        $pdo->exec('DELETE FROM ' . AppConfig::TABLE_APP_SETTINGS . ' WHERE setting_key = ' . $pdo->quote(Database::BUILTIN_RBAC_HASH_KEY));
        $pdo->exec('DELETE FROM ' . AppConfig::TABLE_PERMISSIONS . ' WHERE perm_key = ' . $pdo->quote(AppConfig::PERM_CI_SYSTEM_SETUP));
        $pdo->exec('DELETE FROM ' . AppConfig::TABLE_ROLE_PERMISSIONS . ' WHERE perm_key = ' . $pdo->quote(AppConfig::PERM_CI_SYSTEM_SETUP));
        $pdo->exec('DELETE FROM ' . AppConfig::TABLE_IMPLIED_RULES . ' WHERE source_key = ' . $pdo->quote(AppConfig::PERM_CI_SYSTEM_SETUP));

        $this->reBootstrap($pdo, true);

        $stmt = $pdo->prepare('SELECT parent_key FROM ' . AppConfig::TABLE_PERMISSIONS . ' WHERE perm_key = ?');
        $stmt->execute([AppConfig::PERM_CI_SYSTEM_SETUP]);
        $this->assertSame(AppConfig::PERM_CI_SETTINGS, $stmt->fetchColumn(), '同版本引导应补齐内置权限');

        $ruleStmt = $pdo->prepare('SELECT target_key FROM ' . AppConfig::TABLE_IMPLIED_RULES . ' WHERE source_key = ?');
        $ruleStmt->execute([AppConfig::PERM_CI_SYSTEM_SETUP]);
        $this->assertEqualsCanonicalizing(
            AppConfig::IMPLIED_PERMISSIONS[AppConfig::PERM_CI_SYSTEM_SETUP],
            $ruleStmt->fetchAll(\PDO::FETCH_COLUMN),
            '同版本引导应补齐内置隐含规则'
        );
        $this->assertNotEmpty(Database::readAppSetting($pdo, Database::BUILTIN_RBAC_HASH_KEY), '应记录内置权限指纹');

        $pdo->exec('DELETE FROM ' . AppConfig::TABLE_PERMISSIONS . ' WHERE perm_key = ' . $pdo->quote(AppConfig::PERM_CI_SYSTEM_SETUP));
        $this->reBootstrap($pdo, true);
        $stmt->execute([AppConfig::PERM_CI_SYSTEM_SETUP]);
        $this->assertFalse($stmt->fetchColumn(), '指纹未变化时不应重跑种子');
    }

    public function testBootstrapRemovesObsoleteBuiltinImpliedRules(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        $ins = $pdo->prepare('INSERT INTO ' . AppConfig::TABLE_IMPLIED_RULES . ' (source_key, target_key) VALUES (?, ?)');
        foreach (AppConfig::OBSOLETE_IMPLIED_RULES as $pair) {
            $ins->execute($pair);
        }
        $pdo->exec('DELETE FROM ' . AppConfig::TABLE_APP_SETTINGS . ' WHERE setting_key = ' . $pdo->quote(Database::BUILTIN_RBAC_HASH_KEY));
        $this->reBootstrap($pdo, true);

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM ' . AppConfig::TABLE_IMPLIED_RULES . ' WHERE source_key = ? AND target_key = ?');
        foreach (AppConfig::OBSOLETE_IMPLIED_RULES as $pair) {
            $stmt->execute($pair);
            $this->assertSame(0, (int)$stmt->fetchColumn(), '已下线的内置隐含规则应从数据库移除');
        }
    }

    public function testBootstrapThrowsWhenRbacSeedMissing(): void
    {
        
        Database::init(['driver' => 'sqlite', 'auto_migrate' => false]);

        $pdo = $this->createMemoryPdo();
        $pdo->exec('CREATE TABLE ' . AppConfig::TABLE_ADMIN_USERS . ' (
            username TEXT PRIMARY KEY,
            password_hash TEXT NOT NULL,
            role TEXT NOT NULL DEFAULT "admin",
            systems TEXT NOT NULL DEFAULT "ci,cd",
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP
        )');

        $this->expectException(\RuntimeException::class);
        Database::bootstrap($pdo);
    }

    /**
     * 手动建库模式（DB_AUTO_MIGRATE=false）首次引导：写 seed_version 记录种子已应用，
     * 不写 schema_version。该模式的 DDL（含存量库补列）由运维执行，标记 schema 为当前
     * 会错误地表示表结构已升级。
     */
    public function testManualModeMarksSeedVersionButNotSchemaVersion(): void
    {
        $pdo = $this->createManualModePdo();

        $seedVersion = $pdo->query(
            'SELECT value FROM ' . AppConfig::TABLE_APP_SETTINGS . " WHERE setting_key = 'seed_version'"
        )->fetchColumn();
        $this->assertSame(AppConfig::APP_VERSION, $seedVersion, '手动模式应记录 seed_version');

        $schemaVersion = $pdo->query(
            'SELECT value FROM ' . AppConfig::TABLE_APP_SETTINGS . " WHERE setting_key = 'schema_version'"
        )->fetchColumn();
        $this->assertFalse($schemaVersion, '手动模式不应标记 schema_version');
    }

    /**
     * 手动建库模式命中 seed_version 后应短路，不再每请求重跑 seedRbac 的写库：
     * php-fpm 每请求独立进程，bootstrap() 的进程内标记无法跨请求生效。
     */
    public function testManualModeSkipsRbacSeedWhenSeedVersionMatches(): void
    {
        $pdo = $this->createManualModePdo();
        $before = (int)$pdo->query('SELECT count(*) FROM ' . AppConfig::TABLE_PERMISSIONS)->fetchColumn();

        
        $firstKey = array_key_first(AppConfig::DEFAULT_PERMISSIONS);
        $pdo->exec('DELETE FROM ' . AppConfig::TABLE_PERMISSIONS . ' WHERE perm_key = ' . $pdo->quote($firstKey));
        $this->bootstrapManualMode($pdo);

        $after = (int)$pdo->query('SELECT count(*) FROM ' . AppConfig::TABLE_PERMISSIONS)->fetchColumn();
        $this->assertSame($before - 1, $after, '手动模式命中 seed_version 后不应重复播种');
    }

    /** seed_version 缺失（如代码升级后尚未补种子）时应重新播种补齐，不能永久短路。 */
    public function testManualModeReseedsWhenSeedVersionMissing(): void
    {
        $pdo = $this->createManualModePdo();
        $before = (int)$pdo->query('SELECT count(*) FROM ' . AppConfig::TABLE_PERMISSIONS)->fetchColumn();

        $pdo->exec('DELETE FROM ' . AppConfig::TABLE_APP_SETTINGS . " WHERE setting_key = 'seed_version'");
        $firstKey = array_key_first(AppConfig::DEFAULT_PERMISSIONS);
        $pdo->exec('DELETE FROM ' . AppConfig::TABLE_PERMISSIONS . ' WHERE perm_key = ' . $pdo->quote($firstKey));
        $this->bootstrapManualMode($pdo);

        $after = (int)$pdo->query('SELECT count(*) FROM ' . AppConfig::TABLE_PERMISSIONS)->fetchColumn();
        $this->assertSame($before, $after, 'seed_version 缺失时应重新播种自愈');
    }

    /**
     * 迁移失败归因：MySQL 权限类驱动码 1044/1142/1227、SQLSTATE 42000 与 SQLite 只读库
     * 都归为账号缺 DDL 权限一类，供后台按钮返回 409 与可操作提示，而非裸 500。
     */
    public function testClassifyMigrationErrorDetectsDdlDenial(): void
    {
        $this->assertSame('ddl_denied', Database::classifyMigrationError(
            "SQLSTATE[42000]: Syntax error or access violation: 1142 CREATE command denied to user 'devops'@'%' for table 'ci_job_git_map'",
            '42000',
            1142
        ));
        $this->assertSame('ddl_denied', Database::classifyMigrationError('CREATE command denied', '', 1044));
        $this->assertSame('ddl_denied', Database::classifyMigrationError('Access denied', '', 1227));
        
        
        $this->assertSame('ddl_denied', Database::classifyMigrationError('CREATE command denied for user', '42000'));
        $this->assertSame('ddl_denied', Database::classifyMigrationError('access denied; you need the SUPER privilege', '42000'));
        
        $this->assertSame('ddl_denied', Database::classifyMigrationError('SQLite: attempt to write a readonly database'));
    }

    /** 连接层错误（凭据被拒 / 库不存在 / 连不上）归为 unreachable，与 DDL 权限区分（二者的下一步动作不同）。 */
    public function testClassifyMigrationErrorDetectsUnreachable(): void
    {
        $this->assertSame('unreachable', Database::classifyMigrationError(
            "SQLSTATE[HY000] [1045] Access denied for user 'devops'@'localhost' (using password: YES)",
            'HY000',
            1045
        ));
        $this->assertSame('unreachable', Database::classifyMigrationError('Unknown database', '', 1049));
        $this->assertSame('unreachable', Database::classifyMigrationError('SQLSTATE[HY000] [2002] Connection refused', 'HY000', 2002));
        $this->assertSame('unreachable', Database::classifyMigrationError('SQLSTATE[HY000] [28000] login failed', '28000'));
        $this->assertSame('unreachable', Database::classifyMigrationError('SQLite: unable to open database file'));
        
        $this->assertSame('unreachable', Database::classifyMigrationError('SQLSTATE[HY000]: General error: 14 open_basedir prohibits opening C:\\data\\x.db', 'HY000', 14));
    }

    /**
     * 无法归因的错误保持 other。42000 大类里的语法错误(1064)/重复列(1060) 不能判成缺 DDL 权限：
     * 迁移部分成功后重跑撞 1060 是最常见路径，误判会把排障引向换高权限账号。
     */
    public function testClassifyMigrationErrorFallsBackToOther(): void
    {
        $this->assertSame('other', Database::classifyMigrationError('Duplicate entry for key ci_roles.name', '23000', 1062));
        
        $this->assertSame('other', Database::classifyMigrationError(
            "SQLSTATE[42000]: Syntax error or access violation: 1064 You have an error in your SQL syntax near 'FOO'",
            '42000',
            1064
        ));
        
        $this->assertSame('other', Database::classifyMigrationError(
            'SQLSTATE[42S21]: Column already exists: 1060 Duplicate column name',
            '42S21',
            1060
        ));
        
        $this->assertSame('other', Database::classifyMigrationError('some syntactic problem', '42000'));
        $this->assertSame('other', Database::classifyMigrationError(''));
    }

    /**
     * 自动建库模式：只写 schema_version（seed_version 是手动建库模式的记录键，此模式不写），
     * 结果为 schema_current=true 且无缺失表。
     */
    public function testSchemaStateReportsAlignedInAutoMigrateMode(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        $state = Database::schemaState($pdo);
        $this->assertSame(AppConfig::APP_VERSION, $state['schema_version']);
        $this->assertNull($state['seed_version'], '自动建库模式不写 seed_version（该键服务于手动建库模式的短路）');
        $this->assertTrue($state['schema_current']);
        $this->assertSame([], Database::missingTables($pdo), '建表后不应有缺失表');
    }

    /**
     * 手动建库模式只写 seed_version（不写 schema_version）：schema_current 必须保持 null（未知），
     * 不得用 seed_version 回落判 true。种子（RBAC INSERT）补齐不代表业务表新增列已就绪：
     * 升级漏跑结构迁移时种子照样能补齐，回落判 true 会把新代码配旧表结构报成健康。
     */
    public function testSchemaStateStaysUnknownInManualModeWithoutSchemaVersion(): void
    {
        $pdo = $this->createManualModePdo();

        $state = Database::schemaState($pdo);
        $this->assertNull($state['schema_version'], '手动模式不应有 schema_version');
        $this->assertSame(AppConfig::APP_VERSION, $state['seed_version'], '种子版本仍记录（观测/播种短路用）');
        $this->assertNull($state['schema_current'], '无 schema_version 时必须是「未知」，不得据 seed_version 谎称结构已对齐');
    }

    /** 版本落后（升级了代码还没跑迁移）时 schema_current=false；缺失表清单只在真缺表时非空。 */
    public function testSchemaStateDetectsStaleVersionAndMissingTables(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);
        $pdo->exec('UPDATE ' . AppConfig::TABLE_APP_SETTINGS . " SET value = '0.0.0' WHERE setting_key = 'schema_version'");

        $state = Database::schemaState($pdo);
        $this->assertSame('0.0.0', $state['schema_version']);
        $this->assertFalse($state['schema_current'], '版本不一致应判定为未对齐');
        $this->assertSame([], Database::missingTables($pdo), '版本落后 ≠ 缺表，清单应为空');

        $pdo->exec('DROP TABLE ' . AppConfig::TABLE_PLATFORM_VERSIONS);
        $this->assertSame([AppConfig::TABLE_PLATFORM_VERSIONS], Database::missingTables($pdo));
    }

    /** 两个版本键都没有（既非自动建库也未手动标记）时 schema_current=null（未知），探针不据此降级。 */
    public function testSchemaStateReturnsNullWhenNoVersionRecorded(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);
        $pdo->exec(
            'DELETE FROM ' . AppConfig::TABLE_APP_SETTINGS
            . " WHERE setting_key IN ('schema_version', 'seed_version')"
        );

        $state = Database::schemaState($pdo);
        $this->assertNull($state['schema_version']);
        $this->assertNull($state['seed_version']);
        $this->assertNull($state['schema_current'], '无版本记录应为未知（null），不判降级');
    }

    /**
     * 方向位 schema_ahead：库结构版本高于代码版本，即代码被降级（回滚），current=false + ahead=true。
     * 方向用 version_compare 判定（'99.0.0' > 当前版本）；字符串比较会得出相反结论，故锁住该用例。
     */
    public function testSchemaStateReportsAheadOnCodeDowngrade(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        
        $pdo->exec('UPDATE ' . AppConfig::TABLE_APP_SETTINGS . " SET value = '99.0.0' WHERE setting_key = 'schema_version'");
        $state = Database::schemaState($pdo);
        $this->assertFalse($state['schema_current'], '版本不一致 → 未对齐');
        $this->assertTrue($state['schema_ahead'], '库版本高于代码 → 疑似降级回滚（须用 version_compare，非字典序）');

        
        $pdo->exec('UPDATE ' . AppConfig::TABLE_APP_SETTINGS . " SET value = '0.0.0' WHERE setting_key = 'schema_version'");
        $this->assertFalse(Database::schemaState($pdo)['schema_ahead'], '库版本低于代码不算 ahead');
    }

    /** 无版本记录（未知）时 ahead 必须为 false：没有记录可判定为更高，避免监控误报降级。 */
    public function testSchemaStateReportsAheadFalseWhenNoVersionRecorded(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);
        $pdo->exec('DELETE FROM ' . AppConfig::TABLE_APP_SETTINGS . " WHERE setting_key = 'schema_version'");

        $state = Database::schemaState($pdo);
        $this->assertNull($state['schema_current']);
        $this->assertFalse($state['schema_ahead'], '无记录 → 非 ahead');
    }

    /**
     * 降级后 migrateNow() 会把更新后的标记改写回当前（旧）版本（自动模式 bootstrap 走同一
     * markSchemaCurrent 路径），改写前先经 warnOnVersionDowngrade() 留 warning 日志；
     * 本用例锁住不抛异常且标记被对齐。
     */
    public function testMigrateNowRewritesAheadMarkerToCurrentVersion(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);
        $pdo->exec('UPDATE ' . AppConfig::TABLE_APP_SETTINGS . " SET value = '99.0.0' WHERE setting_key = 'schema_version'");

        $status = Database::migrateNow();
        $this->assertSame(AppConfig::APP_VERSION, $status['schema_version'], '降级后迁移应把标记对齐到当前代码版本');
        $this->assertTrue($status['is_current']);
        $this->assertFalse(Database::schemaState($pdo)['schema_ahead'], '标记已对齐后 ahead 归零');
    }

    /** 空库：missingTables() 列出全部核心表（/healthz 用它解释 schema_current=false 的原因）。 */
    public function testMissingTablesListsEveryCoreTableOnEmptyDatabase(): void
    {
        $pdo = $this->createMemoryPdo();

        $missing = Database::missingTables($pdo);
        $this->assertNotEmpty($missing);
        $this->assertContains(AppConfig::TABLE_APP_SETTINGS, $missing);
        $this->assertContains(AppConfig::TABLE_ADMIN_USERS, $missing);
    }

    /**
     * 不变量：Database::schemaTables() 是显式清单，必须覆盖 AppConfig 里全部应用自有表。
     *
     * 回归背景：ci_api_access_logs 曾被漏在这份清单之外。该表由 ensureTables() 真实创建、
     * 由 cli/cleanup-api-access-logs.php 定时清理，却不在探测清单里，表现为新装实例的数据表
     * 卡片比真实库少一张，/healthz 的 tables_missing 也感知不到它的缺失。
     *
     * 比对逻辑与运行时自检（Database::schemaListDrift()）共用同一份事实：同一个结论会进 error
     * 日志、后台系统信息的数据表一致性行与 /healthz 的 tables_list_drift，升级或打补丁
     * 绕过 CI 的实例也不会少表。
     */
    public function testSchemaProbeListCoversEveryAppOwnedTable(): void
    {
        
        
        $probed = Database::missingTables($this->createMemoryPdo());
        $drift  = Database::schemaListDrift($probed);

        $this->assertSame(
            [],
            $drift['missing'],
            'AppConfig 中的每张应用表都必须出现在 Database::schemaTables() 探测清单里'
            . '（漏加会让后台表清单少表、/healthz 的 tables_missing 也看不见它缺失）'
        );
        $this->assertSame([], $drift['probe_unknown'], '探测清单里出现了不是 AppConfig TABLE_* 常量的表名（手写字符串/笔误？）');
        $this->assertTrue($drift['ok']);
    }

    /**
     * 自检器本身必须有效：把探测清单里的 ci_api_access_logs 摘掉（即清单漏掉该表时的状态），
     * schemaListDrift() 必须点名它，否则运行时提示形同虚设，漏表依旧无人发现。
     */
    public function testSchemaListDriftDetectsMissingProbeEntry(): void
    {
        $probed = Database::missingTables($this->createMemoryPdo());
        $probed = array_values(array_diff($probed, [AppConfig::TABLE_API_ACCESS_LOGS]));

        $drift = Database::schemaListDrift($probed);

        $this->assertFalse($drift['ok']);
        $this->assertSame([AppConfig::TABLE_API_ACCESS_LOGS], $drift['missing'], '漏加的应用表必须被点名（危险方向）');
        $this->assertSame([AppConfig::TABLE_API_ACCESS_LOGS], $drift['tables']);
        $this->assertSame([], $drift['probe_unknown']);
    }

    /**
     * 反向漂移同样要点名：探测清单里手写一个不存在的表名（后台表清单会凭空多一张假表）。
     */
    public function testSchemaListDriftDetectsUnknownProbeEntries(): void
    {
        $probed   = Database::missingTables($this->createMemoryPdo());
        $probed[] = 'ci_typo_table';

        $drift = Database::schemaListDrift($probed);

        $this->assertFalse($drift['ok']);
        $this->assertSame([], $drift['missing'], '自有表一张不少时不报 missing');
        $this->assertSame(['ci_typo_table'], $drift['probe_unknown']);
        $this->assertSame(['ci_typo_table'], $drift['tables']);
    }

    /** 正常代码零漂移：schemaStatus()（后台数据表一致性行的数据源）透出的自检结果必须是 ok。 */
    public function testSchemaStatusExposesCleanListDriftCheck(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        $status = Database::schemaStatus();

        $this->assertArrayHasKey('schema_list_drift', $status);
        $this->assertTrue($status['schema_list_drift']['ok']);
        $this->assertSame([], $status['schema_list_drift']['tables']);
        $this->assertGreaterThan(10, count($status['tables']), '探测清单应覆盖十几张应用表（数字骤降说明 schemaTables() 被误删）');
    }

    /**
     * 只读预检（cli/migrate.php --dry-run 的数据源）：空库时列出全部缺失表，
     * 且确实没写库（ci_app_settings 仍不存在，证明未触发建表/种子）。
     */
    public function testPendingChangesOnEmptyDatabaseReportsTablesAndStaysReadOnly(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();

        $pending = Database::pendingChanges($pdo);

        $this->assertNotEmpty($pending['missing_tables']);
        $this->assertContains(AppConfig::TABLE_APP_SETTINGS, $pending['missing_tables']);
        $this->assertSame([], $pending['missing_columns'], '整表缺失时不逐列报告（避免与「缺失表」重复）');

        
        $this->expectException(\PDOException::class);
        $pdo->query('SELECT 1 FROM ' . AppConfig::TABLE_APP_SETTINGS . ' LIMIT 1');
    }

    /** 只读预检：已建全的库，表与列都没有待补项（与 CLI 迁移后仍缺表的校验口径一致）。 */
    public function testPendingChangesAfterBootstrapIsEmpty(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        $pending = Database::pendingChanges($pdo);
        $this->assertSame([], $pending['missing_tables']);
        $this->assertSame([], $pending['missing_columns']);
    }

    /**
     * 只读预检：存量旧表（缺 columnMigrations 中的列）出现在缺失列而非缺失表，并逐列列出
     * 待补字段。这正是 --dry-run 最有用的场景：存量库升级前先看清会 ALTER 什么。
     */
    public function testPendingChangesReportsLegacyColumnsOfExistingTable(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        
        $pdo->exec('CREATE TABLE ' . AppConfig::TABLE_JOB_GIT_MAP . ' (job_name TEXT PRIMARY KEY, git_platform TEXT)');

        $pending = Database::pendingChanges($pdo);

        $this->assertNotContains(AppConfig::TABLE_JOB_GIT_MAP, $pending['missing_tables'], '已存在的表不算缺失表');
        $this->assertArrayHasKey(AppConfig::TABLE_JOB_GIT_MAP, $pending['missing_columns'], '存在的旧表应逐列报告');
        $this->assertContains('status', $pending['missing_columns'][AppConfig::TABLE_JOB_GIT_MAP]);
    }

    /**
     * 预检与实跑同源：pendingChanges() 报出的缺列，跑一次迁移后必须全部补齐，否则预检会误导运维。
     *
     * 用真实 SQLite 库文件 + Database::connect() 注入连接：migrateNow() 自带 connect()，
     * 只有让 self::$pdo 指向同一个库，才能验证预检结果等于迁移实际补齐的内容。
     */
    public function testPendingChangesMatchesWhatMigrateNowFix(): void
    {
        $dbPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'glue_dryrun_' . getmypid() . '.db';
        @unlink($dbPath);
        Database::reset();
        Database::init(['driver' => 'sqlite', 'path' => $dbPath, 'auto_migrate' => true]);

        $pdo = Database::connect(); 
        
        $pdo->exec('CREATE TABLE ' . AppConfig::TABLE_JOB_GIT_MAP . ' (job_name TEXT PRIMARY KEY, git_platform TEXT)');

        $before = Database::pendingChanges($pdo);
        $this->assertNotEmpty($before['missing_columns'], '预检应报出待补列');

        Database::migrateNow();

        $after = Database::pendingChanges($pdo);
        $this->assertSame([], $after['missing_tables']);
        $this->assertSame([], $after['missing_columns'], '迁移后预检必须清零（预检与实跑同源）');

        Database::reset();
        @unlink($dbPath);
        @unlink($dbPath . '-wal');
        @unlink($dbPath . '-shm');
    }

    /**
     * ci_app_settings 缺失（表没建）时 schemaState() 必须抛异常：探针据此判定库不可用（503），
     * 不能吞掉异常把空库报成 ok。
     */
    public function testSchemaStateThrowsWhenSettingsTableMissing(): void
    {
        $pdo = $this->createMemoryPdo();

        $this->expectException(\PDOException::class);
        Database::schemaState($pdo);
    }

    // ────────────── 降级（回滚）时的播种语义：merge（只补不删）vs prune（按当前代码收敛） ──────────────

    /**
     * 降级走合并播种：新版本授予系统角色的映射必须保留，不得被回滚顺手收窄；
     * 版本标记仍自动改写为当前代码版本，并在改写前留 warning 痕迹。
     */
    public function testDowngradeUsesMergeSeedingAndKeepsNewerMappings(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        
        $extra = $this->firstPermissionNotGrantedToViewer();
        $this->grantRolePermission($pdo, AppConfig::ROLE_VIEWER, $extra);

        
        $this->setVersion($pdo, 'schema_version', '99.0.0');

        $this->reBootstrap($pdo, true); 

        $this->assertTrue(
            $this->roleHasPermission($pdo, AppConfig::ROLE_VIEWER, $extra),
            '降级走合并播种：新版本授予的映射必须保留，而不是被清空重建'
        );
        $this->assertSame(
            AppConfig::APP_VERSION,
            $this->version($pdo, 'schema_version'),
            '降级后版本标记仍会自愈为当前代码版本'
        );
    }

    /** 合并播种的另一半是补：当前代码期望的映射即使被删，降级后也要补回来（只补不删的两个方向）。 */
    public function testDowngradeMergeStillRestoresMappingsExpectedByCurrentCode(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        $expected = AppConfig::DEFAULT_ROLES[AppConfig::ROLE_VIEWER][0];
        $this->revokeRolePermission($pdo, AppConfig::ROLE_VIEWER, $expected);
        $this->assertFalse($this->roleHasPermission($pdo, AppConfig::ROLE_VIEWER, $expected), '前置：先制造缺失');

        $this->setVersion($pdo, 'schema_version', '99.0.0');
        $this->reBootstrap($pdo, true);

        $this->assertTrue(
            $this->roleHasPermission($pdo, AppConfig::ROLE_VIEWER, $expected),
            '合并播种仍要把当前代码期望的映射补上'
        );
    }

    /** 正常升级方向不受影响：仍是 prune —— 系统角色的多余映射会被清理，权限以代码为准。 */
    public function testUpgradeStillPrunesToCurrentDefinitions(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        $extra = $this->firstPermissionNotGrantedToViewer();
        $this->grantRolePermission($pdo, AppConfig::ROLE_VIEWER, $extra);

        $this->setVersion($pdo, 'schema_version', '0.0.0'); 
        $this->reBootstrap($pdo, true);

        $this->assertFalse(
            $this->roleHasPermission($pdo, AppConfig::ROLE_VIEWER, $extra),
            '升级方向必须保持 prune：多余映射按当前代码清理'
        );
    }

    /** 显式迁移（cli/migrate.php / 后台同步库结构）在降级场景下仍按当前代码收敛，避免合并被永久化。 */
    public function testExplicitMigrateOnDowngradeStillPrunes(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        $extra = $this->firstPermissionNotGrantedToViewer();
        $this->grantRolePermission($pdo, AppConfig::ROLE_VIEWER, $extra);
        $this->setVersion($pdo, 'schema_version', '99.0.0');

        Database::migrateNow(); 

        $this->assertFalse(
            $this->roleHasPermission($pdo, AppConfig::ROLE_VIEWER, $extra),
            '显式迁移应把权限收敛到当前代码定义（prune），而不是沿用合并结果'
        );
        $this->assertSame(AppConfig::APP_VERSION, $this->version($pdo, 'schema_version'));
    }

    /** 手动建库模式（DB_AUTO_MIGRATE=false）的降级同样走合并播种，seed_version 一并改写为当前版本。 */
    public function testManualModeDowngradeAlsoUsesMergeSeeding(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        $extra = $this->firstPermissionNotGrantedToViewer();
        $this->grantRolePermission($pdo, AppConfig::ROLE_VIEWER, $extra);
        $this->setVersion($pdo, 'seed_version', '99.0.0'); 

        $this->reBootstrap($pdo, false);

        $this->assertTrue(
            $this->roleHasPermission($pdo, AppConfig::ROLE_VIEWER, $extra),
            '手动模式的降级同样只补不删'
        );
        $this->assertSame(AppConfig::APP_VERSION, $this->version($pdo, 'seed_version'));
    }


    // 降级事件的审计留痕：写进操作日志（后台操作日志可见）

    /** 降级必须落一条操作日志：动作 schema_downgrade、操作人 system、结果 failure、target=被降级到的版本。 */
    public function testDowngradeIsRecordedInOperationLog(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        $this->setVersion($pdo, 'schema_version', '99.0.0');
        $this->reBootstrap($pdo, true);

        $rows = $this->operationLogRows($pdo, 'schema_downgrade');
        $this->assertCount(1, $rows, '降级必须写一条操作日志（文件日志会轮转，审计表可供后台查看）');
        $this->assertSame('system', $rows[0]['username'], '系统级事件以 system 记录');
        $this->assertSame('system', $rows[0]['operator_type'], '操作人类型 system（与 cli/backup-db.php 约定一致）');
        $this->assertSame('failure', $rows[0]['result'], '「检测到异常」记为失败，便于按结果筛选');
        $this->assertSame('99.0.0', $rows[0]['target'], 'target=被降级到的版本（同时作为去重键）');

        $detail = json_decode((string)$rows[0]['detail'], true);
        $this->assertSame('merge', $detail['seed_mode'] ?? null, 'detail 记录本次播种模式，便于事后审计');
        $this->assertSame(AppConfig::APP_VERSION, $detail['current'] ?? null);
    }

    /** 同一个被降级到的版本只记一条：分布式部署下多进程各自检测不应重复记录；不同版本各记一条。 */
    public function testDowngradeOperationLogIsDeduplicatedPerVersion(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        $this->setVersion($pdo, 'schema_version', '99.0.0');
        $this->reBootstrap($pdo, true);
        $this->setVersion($pdo, 'schema_version', '99.0.0'); 
        $this->reBootstrap($pdo, true);
        $this->assertCount(1, $this->operationLogRows($pdo, 'schema_downgrade'), '同一 previous 版本不重复记录');

        $this->setVersion($pdo, 'schema_version', '98.0.0'); 
        $this->reBootstrap($pdo, true);
        $this->assertCount(2, $this->operationLogRows($pdo, 'schema_downgrade'), '不同 previous 版本各记一条');
    }

    /** 正常升级方向不应留下"降级"审计（否则操作日志会被误报污染）。 */
    public function testNormalUpgradeIsNotRecordedAsDowngrade(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        $this->setVersion($pdo, 'schema_version', '0.0.0'); 
        $this->reBootstrap($pdo, true);

        $this->assertCount(0, $this->operationLogRows($pdo, 'schema_downgrade'), '升级不应记为降级');
    }

    // ────────────── 升 / 首次 也要留痕：版本跃迁审计（降级已有，见上一组） ──────────────

    /** 首次初始化建库记 schema_init（success，target 为空表示"此前无版本记录"）。 */
    public function testFirstBootIsRecordedAsSchemaInit(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo); 

        $rows = $this->operationLogRows($pdo, 'schema_init');
        $this->assertCount(1, $rows, '首次建库应记一条 schema_init');
        $this->assertSame('system', $rows[0]['username']);
        $this->assertSame('system', $rows[0]['operator_type']);
        $this->assertSame('success', $rows[0]['result']);
        $this->assertSame('', $rows[0]['target'], '此前无版本记录 → target 为空');

        $detail = json_decode((string)$rows[0]['detail'], true);
        $this->assertSame('schema', $detail['scope'] ?? null, '自动模式是"结构+种子"');
        $this->assertNull($detail['previous'] ?? null);
        $this->assertSame(AppConfig::APP_VERSION, $detail['current'] ?? null);
    }

    /** 自动引导里的版本向前推进记 schema_upgrade（success，target=跃迁前版本）。 */
    public function testUpgradeIsRecordedAsSchemaUpgrade(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        $this->setVersion($pdo, 'schema_version', '0.0.0'); 
        $this->reBootstrap($pdo, true);

        $rows = $this->operationLogRows($pdo, 'schema_upgrade');
        $this->assertCount(1, $rows, '升级应记一条 schema_upgrade');
        $this->assertSame('success', $rows[0]['result'], '升级是正常运维 → success');
        $this->assertSame('0.0.0', $rows[0]['target'], 'target=跃迁前版本');

        $detail = json_decode((string)$rows[0]['detail'], true);
        $this->assertSame('0.0.0', $detail['previous'] ?? null);
        $this->assertSame(AppConfig::APP_VERSION, $detail['current'] ?? null);
    }

    /** 手动建库模式：引导只补种子（seed_version 跃迁）同样记 schema_upgrade，但 scope=seed 以示区分。 */
    public function testManualModeSeedTransitionIsRecordedWithSeedScope(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        $this->setVersion($pdo, 'seed_version', '0.0.0');
        $this->reBootstrap($pdo, false); 

        $rows = $this->operationLogRows($pdo, 'schema_upgrade');
        $this->assertCount(1, $rows);
        $detail = json_decode((string)$rows[0]['detail'], true);
        $this->assertSame('seed', $detail['scope'] ?? null, '手动模式引导只补种子 → scope=seed');
        $this->assertSame('seed_version', $detail['key'] ?? null);
    }

    /**
     * 显式迁移（`cli/migrate.php` / 后台按钮）不写版本跃迁记录，它记录的是"操作"本身
     * （`migrate_schema`，按钮路径在 SystemController、CLI 路径在 cli/migrate.php），避免一次操作两行日志。
     */
    public function testExplicitMigrateDoesNotRecordTransition(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        $this->setVersion($pdo, 'schema_version', '0.0.0');
        Database::migrateNow(); 

        $this->assertCount(0, $this->operationLogRows($pdo, 'schema_upgrade'), '显式迁移不该再记跃迁');
        $this->assertCount(0, $this->operationLogRows($pdo, 'schema_downgrade'));
        $this->assertSame(AppConfig::APP_VERSION, $this->version($pdo, 'schema_version'), '但标记仍要对齐');
    }

    /**
     * 显式迁移在降级方向必须留痕：回滚后用旧代码跑 migrateNow()（回滚 SOP 的对齐步骤），
     * 要记一条 schema_downgrade（channel=explicit_migrate、seed_mode=prune）；正向 / 平级则一条都不记。
     */
    public function testExplicitMigrateDowngradeIsAudited(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        $this->setVersion($pdo, 'schema_version', '99.0.0'); 
        Database::migrateNow(); 

        $this->assertSame(AppConfig::APP_VERSION, $this->version($pdo, 'schema_version'), '标记被改写回当前代码版本');
        $rows = $this->operationLogRows($pdo, 'schema_downgrade');
        $this->assertCount(1, $rows, '降级方向的显式迁移必须留一条方向审计');
        $this->assertSame('failure', $rows[0]['result']);
        $this->assertSame('99.0.0', $rows[0]['target'], 'target=最高被降级版本（去重键）');
        $detail = json_decode((string)$rows[0]['detail'], true);
        $this->assertSame(['schema_version'], $detail['keys'] ?? null, 'detail.keys 列出被拉回旧版本的全部标记键');
        $this->assertSame('99.0.0', $detail['previous'] ?? null);
        $this->assertSame('prune', $detail['seed_mode'] ?? null, '显式迁移始终按当前代码定义收敛');
        $this->assertSame('explicit_migrate', $detail['channel'] ?? null, 'channel 区分显式路径与自动引导');

        Database::migrateNow(); 
        $this->assertCount(1, $this->operationLogRows($pdo, 'schema_downgrade'), '正向/平级迁移不产生降级审计');
    }

    /**
     * 去重键必须按 channel 区分：同一回滚事件里，先发生的自动引导降级（merge）不得把随后的
     * 显式迁移降级（prune）审计行吞掉，两者后果不同，后台都要能查到。
     */
    public function testExplicitDowngradeAuditIsNotSwallowedByBootstrapDedup(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        $this->setVersion($pdo, 'schema_version', '99.0.0');
        $this->reBootstrap($pdo, true); 

        $this->setVersion($pdo, 'schema_version', '99.0.0');
        Database::migrateNow(); 

        $rows = $this->operationLogRows($pdo, 'schema_downgrade');
        $this->assertCount(2, $rows, '自动引导与显式迁移的降级审计互不去重（同一 target、后果不同）');
        $channels = array_map(
            static function (array $r): string {
                return json_decode((string)$r['detail'], true)['channel'] ?? '(none)';
            },
            $rows
        );
        $this->assertContains('bootstrap', $channels, '自动引导降级行带 channel=bootstrap');
        $this->assertContains('explicit_migrate', $channels, '显式迁移降级行带 channel=explicit_migrate');
    }

    // ────────────── seedRbac 部分失败必须 fail-fast（不能再"记日志继续"） ──────────────

    /**
     * 部分失败必须 fail-fast：用 SQLite 触发器让角色权限的清理（prune DELETE）必然失败，
     * 断言 ①抛异常 ②版本标记未被推进（下次引导重试）③文件日志 + 操作日志（`rbac_seed_failed`）都留痕
     * ④同一次失败在去重窗口内不重复写审计（否则失败期间每个请求都会刷一行）。
     */
    public function testPartialSeedFailureThrowsAndKeepsVersionMarker(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        
        $pdo->exec(
            'CREATE TRIGGER fail_rp_delete BEFORE DELETE ON ' . AppConfig::TABLE_ROLE_PERMISSIONS
            . " BEGIN SELECT RAISE(ABORT, 'forced seed failure'); END"
        );
        $this->setVersion($pdo, 'schema_version', '0.0.0'); 

        $caught = null;
        try {
            $this->reBootstrap($pdo, true);
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught, '部分失败必须抛异常，而不是静默继续');
        $this->assertStringContainsString('RBAC seeding partially failed', $caught->getMessage());
        $this->assertSame('0.0.0', $this->version($pdo, 'schema_version'), '失败后不得推进版本标记');

        $rows = $this->operationLogRows($pdo, 'rbac_seed_failed');
        $this->assertCount(1, $rows, '部分失败要写进操作日志');
        $this->assertSame('failure', $rows[0]['result']);
        $this->assertSame('system', $rows[0]['username']);
        $detail = json_decode((string)$rows[0]['detail'], true);
        $this->assertGreaterThanOrEqual(1, (int)($detail['count'] ?? 0), 'detail.count 记录失败项数');
        $this->assertStringContainsString('forced', (string)($detail['sample'][0]['error'] ?? ''), 'sample 带真实错误便于排障');

        
        try {
            $this->reBootstrap($pdo, true);
        } catch (\RuntimeException $e) {
            
        }
        $this->assertCount(1, $this->operationLogRows($pdo, 'rbac_seed_failed'), '去重窗口内同一次失败只记一条');
    }

    /**
     * 读某个 action 的操作日志行（按 id 正序）。
     *
     * @param \PDO   $pdo
     * @param string $action
     * @return list<array<string,mixed>>
     */
    private function operationLogRows(\PDO $pdo, string $action): array
    {
        $stmt = $pdo->prepare(
            'SELECT username, action, target, detail, result, operator_type'
            . ' FROM ' . AppConfig::TABLE_OPERATION_LOGS . ' WHERE action = ? ORDER BY id'
        );
        $stmt->execute([$action]);
        return $stmt->fetchAll();
    }


    /**
     * 构造纯手工建库 + DB_AUTO_MIGRATE=false 的库：先用自动模式建全表，
     * 再清掉 schema_version，等价于运维只跑了 database/*.sql（脚本不含该键），
     * 最后按手动模式引导一次。
     */
    private function createManualModePdo(): \PDO
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);
        $pdo->exec('DELETE FROM ' . AppConfig::TABLE_APP_SETTINGS . " WHERE setting_key = 'schema_version'");

        $this->bootstrapManualMode($pdo);
        return $pdo;
    }

    private function bootstrapManualMode(\PDO $pdo): void
    {
        $this->reBootstrap($pdo, false);
    }

    /** viewer 未被授予的某个权限键（用于模拟新版本多授的权限）。 */
    private function firstPermissionNotGrantedToViewer(): string
    {
        foreach (array_keys(AppConfig::DEFAULT_PERMISSIONS) as $key) {
            if (!in_array($key, AppConfig::DEFAULT_ROLES[AppConfig::ROLE_VIEWER], true)) {
                return $key;
            }
        }
        $this->fail('DEFAULT_ROLES[viewer] 不应覆盖全部权限');
    }

    private function grantRolePermission(\PDO $pdo, string $role, string $permKey): void
    {
        $pdo->prepare(
            'INSERT OR IGNORE INTO ' . AppConfig::TABLE_ROLE_PERMISSIONS . ' (role_id, perm_key)'
            . ' SELECT id, ? FROM ' . AppConfig::TABLE_ROLES . ' WHERE name = ?'
        )->execute([$permKey, $role]);
    }

    private function revokeRolePermission(\PDO $pdo, string $role, string $permKey): void
    {
        $pdo->prepare(
            'DELETE FROM ' . AppConfig::TABLE_ROLE_PERMISSIONS
            . ' WHERE perm_key = ? AND role_id = (SELECT id FROM ' . AppConfig::TABLE_ROLES . ' WHERE name = ?)'
        )->execute([$permKey, $role]);
    }

    private function roleHasPermission(\PDO $pdo, string $role, string $permKey): bool
    {
        $stmt = $pdo->prepare(
            'SELECT 1 FROM ' . AppConfig::TABLE_ROLE_PERMISSIONS . ' rp'
            . ' JOIN ' . AppConfig::TABLE_ROLES . ' r ON r.id = rp.role_id'
            . ' WHERE r.name = ? AND rp.perm_key = ? LIMIT 1'
        );
        $stmt->execute([$role, $permKey]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * 设置某个版本键的值（upsert，不是 UPDATE）。
     *
     * 必须用 upsert：自动建库模式只写 `schema_version`、不写 `seed_version`，
     * 若用 UPDATE 去改 seed_version 会匹配 0 行，手动模式就会把它当成"升级"而不是"降级"。
     */
    private function setVersion(\PDO $pdo, string $key, string $value): void
    {
        $pdo->prepare(
            'INSERT OR REPLACE INTO ' . AppConfig::TABLE_APP_SETTINGS . ' (setting_key, value, updated_at)'
            . ' VALUES (?, ?, 0)'
        )->execute([$key, $value]);
    }

    private function version(\PDO $pdo, string $key): ?string
    {
        $stmt = $pdo->prepare('SELECT value FROM ' . AppConfig::TABLE_APP_SETTINGS . ' WHERE setting_key = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetchColumn();
        return ($row === false) ? null : (string) $row;
    }

    // ────────────── 分布式变体：自动迁移的租约锁互斥（runExclusively） ──────────────

    /** 无竞争：持有者执行迁移并在 finally 释放锁（不留残余租约行）。 */
    public function testMigrationLockHolderRunsAndReleasesLock(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo); 

        $this->setVersion($pdo, 'schema_version', '0.0.0');
        $this->reBootstrap($pdo, true); 

        $this->assertSame(AppConfig::APP_VERSION, $this->version($pdo, 'schema_version'), '迁移完成、标记对齐');
        $this->assertSame(0, $this->cacheRowCount($pdo, 'lock:schema_migration'), '完成后必须释放锁（不留残余租约）');
    }

    /** 竞争者 + 持有者崩溃（租约过期）：先等待、约 1 秒后接管完成迁移并释放，而非空等超时。 */
    public function testMigrationLoserTakesOverWhenLeaseExpires(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);
        $this->setVersion($pdo, 'schema_version', '0.0.0');

        
        
        $holder = Database::tryAcquireLock('schema_migration', 2);
        if ($holder === null) {
            self::fail('测试前置失败：无法抢到模拟锁');
        }

        Database::reset();
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        Database::setMigrationWaitForTest(5, 0.2); 
        try {
            $start   = microtime(true);
            Database::bootstrap($pdo);
            $elapsed = microtime(true) - $start;

            $this->assertSame(AppConfig::APP_VERSION, $this->version($pdo, 'schema_version'), '接管后完成迁移');
            $this->assertGreaterThan(0.8, $elapsed, '确实等待过（租约过期后才接管，TTL=2 实际寿命 1~2s）');
            $this->assertLessThan(5.0, $elapsed, '在等待窗口内接管，未走到超时硬跑');
        } finally {
            Database::setMigrationWaitForTest(null, null);
        }
        $this->assertSame(0, $this->cacheRowCount($pdo, 'lock:schema_migration'), '接管者完成后同样释放锁');
    }

    /** 竞争者 + 持有者健在（租约不过期）：轮询超时后 fail-closed 中止，不并发跑迁移、不动他人锁。 */
    public function testMigrationLoserHardRunsAfterWaitTimeout(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);
        $this->setVersion($pdo, 'schema_version', '0.0.0');

        $holder = Database::tryAcquireLock('schema_migration', 300);
        if ($holder === null) {
            self::fail('测试前置失败：无法抢到模拟锁');
        }

        Database::reset();
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        Database::setMigrationWaitForTest(1, 0.1);
        try {
            Database::bootstrap($pdo);
            $this->fail('等待超时且锁被他人持有时，应 fail-closed 中止，不得并发跑迁移');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Timed out waiting for the database migration lock', $e->getMessage());
        } finally {
            Database::setMigrationWaitForTest(null, null);
        }

        $this->assertSame('0.0.0', $this->version($pdo, 'schema_version'), 'loser 中止后迁移未完成');
        $rows = $this->cacheRows($pdo, 'lock:schema_migration');
        $this->assertCount(1, $rows, '不碰他人持有的锁');
        $this->assertSame($holder, (string) $rows[0]['value'], '锁仍由原持有者持有');
        Database::releaseLock('schema_migration', $holder);
    }

    /** @return list<array<string,mixed>> */
    private function cacheRows(\PDO $pdo, string $key): array
    {
        $stmt = $pdo->prepare('SELECT cache_key, value FROM ' . AppConfig::TABLE_CACHE . ' WHERE cache_key = ?');
        $stmt->execute([$key]);
        
        $rows = $stmt->fetchAll();
        return $rows;
    }

    private function cacheRowCount(\PDO $pdo, string $lockName): int
    {
        return count($this->cacheRows($pdo, 'lock:' . $lockName));
    }

    /** 模拟新进程再引导一次：同一 PDO，清掉进程内的幂等标记。 */
    private function reBootstrap(\PDO $pdo, bool $autoMigrate): void
    {
        Database::reset();
        Database::init(['driver' => 'sqlite', 'auto_migrate' => $autoMigrate]);
        Database::bootstrap($pdo);
    }

    /**
     * v2.9.0 表名收口：存量旧表名库 bootstrap 时应幂等 RENAME 到 ci_ 前缀新名，
     * 数据/种子保留、旧表回收、外键引用跟随改写（integrated_services → ci_api_tokens）。
     */
    public function testLegacyTablesAreRenamedInPlaceWithDataPreserved(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo); 

        
        foreach (AppConfig::LEGACY_TABLE_NAMES as $old => $new) {
            $pdo->exec("ALTER TABLE {$new} RENAME TO {$old}");
        }
        $pdo->exec('DELETE FROM ' . AppConfig::TABLE_APP_SETTINGS . " WHERE setting_key IN ('schema_version','seed_version')");

        
        Database::reset();
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        Database::bootstrap($pdo);

        foreach (AppConfig::LEGACY_TABLE_NAMES as $old => $new) {
            $this->assertFalse($this->sqliteTableExists($pdo, $old), "{$old} 应被 RENAME 回收");
            $this->assertTrue($this->sqliteTableExists($pdo, $new), "{$new} 应存在");
        }

        
        $roleCount = (int)$pdo->query('SELECT count(*) FROM ' . AppConfig::TABLE_ROLES)->fetchColumn();
        $this->assertGreaterThan(0, $roleCount, '角色数据应在改名后保留');

        
        
        $pdo->exec('PRAGMA foreign_keys=ON');
        $pdo->exec('INSERT INTO ' . AppConfig::TABLE_API_TOKENS . ' (name, token_hash, scopes) VALUES (\'svc\', \'ab\'\'cd\', \'cd.build\')');
        $tokenId = (int)$pdo->lastInsertId();
        $pdo->exec('INSERT INTO ' . AppConfig::TABLE_INTEGRATED_SERVICES . ' (service_name, enabled, provision, api_token_id) VALUES (\'cd\', 1, \'auto\', ' . $tokenId . ')');
        $pdo->exec('DELETE FROM ' . AppConfig::TABLE_API_TOKENS . ' WHERE id = ' . $tokenId);
        $ref = $pdo->query('SELECT api_token_id FROM ' . AppConfig::TABLE_INTEGRATED_SERVICES . " WHERE service_name = 'cd'")->fetchColumn();
        $this->assertNull($ref, 'RENAME 后 ON DELETE SET NULL 仍应生效');
    }

    private function sqliteTableExists(\PDO $pdo, string $table): bool
    {
        $stmt = $pdo->prepare("SELECT count(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$table]);
        return (int)$stmt->fetchColumn() > 0;
    }

    /** 指定表的列名清单（PRAGMA table_info，按定义顺序）。 */
    private function sqliteColumns(\PDO $pdo, string $table): array
    {
        $cols = [];
        foreach ($pdo->query("PRAGMA table_info({$table})")->fetchAll() as $row) {
            $cols[] = (string)$row['name'];
        }
        return $cols;
    }

    /** 取映射行的 registry_repository；行不存在直接断言失败（用错 job 名时不静默通过）。 */
    private function registryRepositoryOf(\PDO $pdo, string $jobName): ?string
    {
        $stmt = $pdo->prepare('SELECT registry_repository FROM ' . AppConfig::TABLE_JOB_GIT_MAP . ' WHERE job_name = ?');
        $stmt->execute([$jobName]);
        $value = $stmt->fetchColumn();
        $this->assertNotFalse($value, "映射行 {$jobName} 应存在");
        return $value === null ? null : (string)$value;
    }

    // ────────────── v2.11.0 列改名（harbor_repository → registry_repository） ──────────────

    /**
     * 存量库（只有旧列 harbor_repository）bootstrap 应先回填到新列、再 DROP 旧列：
     * 映射表只留 registry_repository 单一仓库字段，与全局 registry_type 构成排它。
     * 同时锁住两个方向：新列已有值时不被旧列覆盖、旧列为空时不回填出空串；
     * 回填+删列后再次引导幂等（旧列已回收，DROP 分支跳过）。
     */
    public function testLegacyHarborRepositoryColumnIsBackfilledThenDropped(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo); 

        
        $pdo->exec('ALTER TABLE ' . AppConfig::TABLE_JOB_GIT_MAP . ' ADD COLUMN harbor_repository TEXT');
        $stmt = $pdo->prepare(
            'INSERT INTO ' . AppConfig::TABLE_JOB_GIT_MAP
            . ' (job_name, current_path, registry_repository, harbor_repository) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute(['team/app', 'team/app', null, 'team/project/image']); 
        $stmt->execute(['team/keep', 'team/keep', 'new/repo', 'old/repo']);   
        $stmt->execute(['team/empty', 'team/empty', null, '']);               
        $pdo->exec(
            'DELETE FROM ' . AppConfig::TABLE_APP_SETTINGS
            . " WHERE setting_key = '" . Database::SCHEMA_VERSION_KEY . "'"
        );

        $this->reBootstrap($pdo, true);

        $cols = $this->sqliteColumns($pdo, AppConfig::TABLE_JOB_GIT_MAP);
        $this->assertContains('registry_repository', $cols, '改名后新列应在');
        $this->assertNotContains('harbor_repository', $cols, '回填完成后旧列应被 DROP');
        $this->assertSame('team/project/image', $this->registryRepositoryOf($pdo, 'team/app'), '旧列数据应搬到新列');
        $this->assertSame('new/repo', $this->registryRepositoryOf($pdo, 'team/keep'), '新列已有值不得被旧列覆盖');
        $this->assertNull($this->registryRepositoryOf($pdo, 'team/empty'), '旧列为空不得回填成空串');

        
        $this->reBootstrap($pdo, true);
        $this->assertNotContains('harbor_repository', $this->sqliteColumns($pdo, AppConfig::TABLE_JOB_GIT_MAP));
        $this->assertSame('team/project/image', $this->registryRepositoryOf($pdo, 'team/app'));
    }

    /**
     * DROP COLUMN 失败不得阻断 bootstrap：旧版 SQLite（< 3.35）整体不支持 DROP COLUMN，
     * 被索引/约束引用的列同样删不掉，两种环境在生产上都会抛 PDOException。
     * 旧列删不掉无害（读写只用 registry_repository），故只降级为告警：
     * 升级照常完成、回填结果保留、旧列留存（日后在支持的库上引导时再回收）。
     */
    public function testLegacyColumnDropFailureDoesNotAbortBootstrap(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo); 

        
        $pdo->exec('ALTER TABLE ' . AppConfig::TABLE_JOB_GIT_MAP . ' ADD COLUMN harbor_repository TEXT');
        $pdo->exec(
            'CREATE INDEX idx_legacy_harbor_repository ON ' . AppConfig::TABLE_JOB_GIT_MAP . ' (harbor_repository)'
        );
        $stmt = $pdo->prepare(
            'INSERT INTO ' . AppConfig::TABLE_JOB_GIT_MAP
            . ' (job_name, current_path, registry_repository, harbor_repository) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute(['team/app', 'team/app', null, 'team/project/image']);
        $pdo->exec(
            'DELETE FROM ' . AppConfig::TABLE_APP_SETTINGS
            . " WHERE setting_key = '" . Database::SCHEMA_VERSION_KEY . "'"
        );

        $this->reBootstrap($pdo, true); 

        $cols = $this->sqliteColumns($pdo, AppConfig::TABLE_JOB_GIT_MAP);
        $this->assertContains('harbor_repository', $cols, 'DROP 失败时旧列保留（无害，不得因此让升级失败）');
        $this->assertSame(
            'team/project/image',
            $this->registryRepositoryOf($pdo, 'team/app'),
            '回填发生在 DROP 之前，数据不受 DROP 失败影响'
        );
        $this->assertTrue($this->sqliteTableExists($pdo, AppConfig::TABLE_JOB_GIT_MAP), '表结构应保持可用');
    }

    /**
     * 两个方言的建表脚本都只应出现 registry_repository：旧列名一旦回流到 DDL，
     * 新装库又会生出「一半 harbor 一半 registry」的两列结构。
     */
    public function testInitScriptsUseOnlyRegistryRepositoryColumn(): void
    {
        foreach (['mysql_init.sql', 'sqlite_init.sql'] as $file) {
            $sql = (string)file_get_contents(__DIR__ . '/../../database/' . $file);
            $this->assertStringContainsString('registry_repository', $sql, "{$file} 应含 registry_repository");
            $this->assertStringNotContainsString('harbor_repository', $sql, "{$file} 不应再出现 harbor_repository");
        }
    }

    // ────────────── v2.9.0 列结构对账（columnSpecs / columnDrift / reconcileColumns） ──────────────

    /**
     * SQLite 无 VARCHAR 长度语义：columnDrift() 必须返回空集（不能误报告警），
     * reconcileColumns() 不报错且每进程只执行一次（幂等去重）。
     */
    public function testColumnDriftIsEmptyOnSqliteAndReconcileIsIdempotent(): void
    {
        Database::init(['driver' => 'sqlite', 'auto_migrate' => true]);
        $pdo = $this->createMemoryPdo();
        Database::bootstrap($pdo);

        $this->assertSame([], Database::columnDrift($pdo), 'SQLite 不对账列宽');
        $this->assertSame([], Database::reconcileColumns($pdo, false), '无漂移时无修复项');
        
        $this->assertSame([], Database::reconcileColumns($pdo, true));
    }

    /**
     * safe 判定纯函数：同类 VARCHAR 只增不减才允许自动 MODIFY。
     * 锁住三组方向：32→255 扩容安全、512→255 缩容危险、跨类型族危险。
     */
    public function testWidenVarcharSafetyClassification(): void
    {
        $widen = \Closure::bind(static function (string $a, string $b): bool {
            return Database::isWidenVarchar($a, $b);
        }, null, Database::class);

        $this->assertTrue($widen('varchar(32)', 'varchar(255)'), '32→255 是安全扩容');
        $this->assertTrue($widen('varchar(128)', 'varchar(255)'), '128→255 是安全扩容');
        $this->assertFalse($widen('varchar(512)', 'varchar(255)'), '512→255 是缩容，有截断风险，禁止自动改');
        $this->assertFalse($widen('text', 'varchar(255)'), '跨类型族禁止自动改');
        $this->assertFalse($widen('int', 'varchar(255)'), '跨类型族禁止自动改');
    }

    /**
     * 对账清单必须与建表脚本同源：columnSpecs() 登记的每个期望类型都要能在
     * mysql_init.sql 的同表同列找到一致定义，否则自愈会把库"修"成与新装库不一致的结构。
     * 这是防遗漏的关键一环——改了建表脚本忘了登记（或反之），本测试即失败。
     */
    public function testColumnSpecsMatchMysqlInitScript(): void
    {
        $specs = $this->invokePrivateStatic('columnSpecs');
        $sql   = (string) file_get_contents(__DIR__ . '/../../database/mysql_init.sql');

        foreach ($specs as $table => $columns) {
            $this->assertMatchesRegularExpression(
                '/CREATE TABLE IF NOT EXISTS `' . preg_quote($table, '/') . '`/i',
                $sql,
                "columnSpecs 登记了 {$table}，但 mysql_init.sql 中找不到该表"
            );
            foreach ($columns as $column => $definition) {
                $actualType = $this->mysqlScriptColumnType($sql, $table, $column);
                $this->assertNotNull(
                    $actualType,
                    "columnSpecs 登记了 {$table}.{$column}，但 mysql_init.sql 建表语句中没有这一列"
                );
                $expectedType = $this->invokePrivateStatic('normalizeColumnType', [
                    $this->invokePrivateStatic('firstTypeToken', [$definition]),
                ]);
                $this->assertSame(
                    $expectedType,
                    strtolower((string) preg_replace('/\s+/', '', (string) $actualType)),
                    "{$table}.{$column} 的对账期望与 mysql_init.sql 不一致（两处必须同步修改）"
                );
            }
        }
    }

    /**
     * 防 DDL 语法漂移：在真实 MySQL 上全量跑 ensureTables() 的 MySQL 分支建表语句。
     *
     * 回归背景：ci_oauth_clients 的 `system` 列是 MySQL 保留字，mysql_init.sql 加了反引号、
     * ensureTables() 的 PHP 建表语句却漏了。因 ensureTables() 只在 schema_version 变更时才执行，
     * 该错误一直潜伏，直到升 APP_VERSION 触发全量建表才在真实 MySQL 上 1064 → 500。
     * SQLite 对保留字不敏感、永远测不出这类漂移，故必须在真实 MySQL 上执行 DDL 校验。
     */
    public function testEnsureTablesDdlIsValidOnMysql(): void
    {
        $adminPdo = $this->mysqlTestPdo();
        if ($adminPdo === null) {
            $this->markTestSkipped('MySQL 测试实例不可用（GLUE_TEST_MYSQL_* 未配置或连不上），跳过 DDL 语法校验');
        }

        $dbName = 'glue_test_ddl_' . getmypid();
        $adminPdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4");
        try {
            $pdo = $this->mysqlTestPdo($dbName);
            $this->assertNotNull($pdo);

            Database::reset();
            Database::init(['driver' => 'mysql', 'auto_migrate' => true]);
            
            Database::bootstrap($pdo);

            
            $this->assertSame([], Database::missingTables($pdo));
            
            $version = $pdo->query(
                'SELECT value FROM ' . AppConfig::TABLE_APP_SETTINGS . " WHERE setting_key = 'schema_version'"
            )->fetchColumn();
            $this->assertSame(AppConfig::APP_VERSION, $version);
        } finally {
            $adminPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
            Database::reset();
        }
    }

    /**
     * MySQL 端到端（无 MySQL 时自动跳过）：
     *  ① varchar(32)/(128) 的存量列被 columnDrift 标 safe，reconcileColumns 后扩为 varchar(255)；
     *  ② 反向把列宽改成 varchar(512)（比期望宽）必须标 safe=false，strict 修复也不改动、不抛异常。
     */
    public function testMysqlColumnDriftIsWidenedAndNarrowingIsLeftUntouched(): void
    {
        $adminPdo = $this->mysqlTestPdo();
        if ($adminPdo === null) {
            $this->markTestSkipped('MySQL 测试实例不可用（GLUE_TEST_MYSQL_* 未配置或连不上），跳过端到端对账测试');
        }

        $dbName = 'glue_test_reconcile_' . getmypid();
        $adminPdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4");
        try {
            $pdo = $this->mysqlTestPdo($dbName);
            $this->assertNotNull($pdo);
            $pdo->exec('CREATE TABLE ' . AppConfig::TABLE_ADMIN_USERS . ' (
                id INT AUTO_INCREMENT PRIMARY KEY,
                role VARCHAR(32) NOT NULL DEFAULT ' . $pdo->quote(AppConfig::ROLE_ADMIN) . ',
                systems VARCHAR(128) NOT NULL DEFAULT ' . $pdo->quote('ci,cd') . '
            )');

            Database::reset();
            Database::init(['driver' => 'mysql', 'auto_migrate' => true]);

            $drift = Database::columnDrift($pdo);
            $this->assertCount(2, $drift, 'role/systems 两列都应被报告');
            foreach ($drift as $d) {
                $this->assertTrue($d['safe'], "{$d['column']} {$d['actual']}→{$d['expected']} 应判为安全扩容");
            }

            $fixed = Database::reconcileColumns($pdo, true);
            $this->assertCount(2, $fixed);
            $this->assertSame('varchar(255)', $this->mysqlColumnType($pdo, AppConfig::TABLE_ADMIN_USERS, 'role'));
            $this->assertSame('varchar(255)', $this->mysqlColumnType($pdo, AppConfig::TABLE_ADMIN_USERS, 'systems'));
            $this->assertSame([], Database::columnDrift($pdo), '对齐后对账清零');

            
            $pdo->exec('ALTER TABLE ' . AppConfig::TABLE_ADMIN_USERS . ' MODIFY COLUMN role VARCHAR(512)');
            Database::reset();
            Database::init(['driver' => 'mysql', 'auto_migrate' => true]);
            $drift = Database::columnDrift($pdo);
            $this->assertCount(1, $drift);
            $this->assertFalse($drift[0]['safe'], '512→255 是缩容，必须 safe=false');
            Database::reconcileColumns($pdo, true); 
            $this->assertSame(
                'varchar(512)',
                $this->mysqlColumnType($pdo, AppConfig::TABLE_ADMIN_USERS, 'role'),
                '不可自动修复的漂移必须保持原样'
            );
        } finally {
            $adminPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
            Database::reset();
        }
    }

    /**
     * @param list<mixed> $args
     */
    private function invokePrivateStatic(string $method, array $args = []): mixed
    {
        $m = new \ReflectionMethod(Database::class, $method);
        $m->setAccessible(true);
        return $m->invokeArgs(null, $args);
    }

    /** 从 mysql_init.sql 文本中提取指定表.列的原始类型 token（如 VARCHAR(255)）。 */
    private function mysqlScriptColumnType(string $sql, string $table, string $column): ?string
    {
        if (!preg_match(
            '/CREATE TABLE IF NOT EXISTS `' . preg_quote($table, '/') . '`(.*?)\n\)/is',
            $sql,
            $block
        )) {
            return null;
        }
        foreach (preg_split('/\r?\n/', $block[1]) as $line) {
            if (preg_match('/^\s*`?' . preg_quote($column, '/') . '`?\s+([A-Za-z]+(?:\s*\([^)]*\))?)/', $line, $m)) {
                return $m[1];
            }
        }
        return null;
    }

    /** 连接 MySQL 测试实例（连不上返回 null，由调用方 skip）；传库名时连接到该库。 */
    private function mysqlTestPdo(?string $dbName = null): ?\PDO
    {
        $host = (string) (getenv('GLUE_TEST_MYSQL_HOST') ?: '127.0.0.1');
        $port = (string) (getenv('GLUE_TEST_MYSQL_PORT') ?: '3306');
        $user = (string) (getenv('GLUE_TEST_MYSQL_USER') ?: 'root');
        $pass = getenv('GLUE_TEST_MYSQL_PASS');
        $pass = $pass === false ? '123456' : $pass;
        $dsn  = 'mysql:host=' . $host . ';port=' . $port . ($dbName !== null ? ';dbname=' . $dbName : '') . ';charset=utf8mb4';
        try {
            return new \PDO($dsn, $user, $pass, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_TIMEOUT => 3,
            ]);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function mysqlColumnType(\PDO $pdo, string $table, string $column): string
    {
        $stmt = $pdo->prepare(
            'SELECT COLUMN_TYPE FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $stmt->execute([$table, $column]);
        return strtolower((string) $stmt->fetchColumn());
    }

    private function createMemoryPdo(): \PDO
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        return $pdo;
    }

    /**
     * 多容器首启并发建索引会撞 MySQL 1061；「同名索引已存在」是幂等成功，
     * 不得记成 ERROR。但真正的 DDL 失败（语法错 / 权限不足）仍须照常上报。
     */
    public function testDuplicateIndexErrorIsIdempotentButOtherDdlErrorsAreNot(): void
    {
        $dup = new \PDOException("SQLSTATE[42000]: Syntax error or access violation: 1061 Duplicate key name 'idx_api_access_logs_result'");
        $dup->errorInfo = ['42000', 1061, "Duplicate key name 'idx_api_access_logs_result'"];
        $this->assertTrue(\App\Service\SchemaMigrator::isDuplicateIndexError($dup));

        // 包装层丢掉 errorInfo 时，仅凭消息也要能识别
        $byMessage = new \PDOException("SQLSTATE[42000]: 1061 Duplicate key name 'idx_x'");
        $this->assertTrue(\App\Service\SchemaMigrator::isDuplicateIndexError($byMessage));

        // SQLite 分支的历史库冲突
        $this->assertTrue(\App\Service\SchemaMigrator::isDuplicateIndexError(
            new \PDOException('index idx_x already exists')
        ));

        $syntax = new \PDOException('SQLSTATE[42000]: Syntax error near CREATE INDEX');
        $syntax->errorInfo = ['42000', 1064, 'syntax error'];
        $this->assertFalse(\App\Service\SchemaMigrator::isDuplicateIndexError($syntax));
        $this->assertFalse(\App\Service\SchemaMigrator::isDuplicateIndexError(
            new \PDOException('SQLSTATE[42000]: Access denied for user')
        ));
        $this->assertFalse(\App\Service\SchemaMigrator::isDuplicateIndexError(
            new \RuntimeException('Duplicate key name')
        ));
    }

    /** createIndex 的 catch 必须挂上幂等判定，否则每次并发首启都会刷一条 ERROR 日志。 */
    public function testCreateIndexWiringUsesDuplicateIndexGuard(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../src/Service/SchemaMigrator.php');
        $this->assertStringContainsString('self::isDuplicateIndexError($e)', $source);
        $this->assertStringContainsString(
            'if (self::isDuplicateIndexError($e)) {',
            $source
        );
    }

    /** DataRepairer 的 uniq_security_check 也必须走同样的 1061 幂等保护。 */
    public function testSecurityChecksUniqueIndexUsesDuplicateIndexGuard(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../src/Service/DataRepairer.php');
        $this->assertStringContainsString('SchemaMigrator::isDuplicateIndexError($e)', $source);
        $this->assertStringContainsString(
            'if (!SchemaMigrator::isDuplicateIndexError($e)) {',
            $source
        );
    }
}
