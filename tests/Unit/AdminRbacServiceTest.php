<?php
declare(strict_types=1);

namespace App\Test\Unit;

use App\Config\AppConfig;
use App\Service\AdminRbacService;
use PHPUnit\Framework\TestCase;

/**
 * AdminRbacService 隐含规则相关单测：环检测与「按被删规则定向剪枝」。
 *
 * 依赖 SQLite 内存库（自建 ci_implied_rules / ci_roles / ci_role_permissions），不触网。
 */
class AdminRbacServiceTest extends TestCase
{
    private \PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $this->pdo->exec('CREATE TABLE ' . AppConfig::TABLE_IMPLIED_RULES . ' (source_key TEXT, target_key TEXT, PRIMARY KEY(source_key, target_key))');
        $this->pdo->exec('CREATE TABLE ' . AppConfig::TABLE_ROLES . ' (id INTEGER PRIMARY KEY, is_system INTEGER DEFAULT 0)');
        $this->pdo->exec('CREATE TABLE ' . AppConfig::TABLE_ROLE_PERMISSIONS . ' (role_id INTEGER, perm_key TEXT, PRIMARY KEY(role_id, perm_key))');
    }

    private function svc(): AdminRbacService
    {
        return new AdminRbacService($this->pdo);
    }

    private function addRule(string $s, string $t): void
    {
        $this->pdo->prepare('INSERT INTO ' . AppConfig::TABLE_IMPLIED_RULES . ' (source_key, target_key) VALUES (?, ?)')->execute([$s, $t]);
    }

    private function addRole(int $id, bool $system = false): void
    {
        $this->pdo->prepare('INSERT INTO ' . AppConfig::TABLE_ROLES . ' (id, is_system) VALUES (?, ?)')->execute([$id, $system ? 1 : 0]);
    }

    private function addPerm(int $role, string $perm): void
    {
        $this->pdo->prepare('INSERT INTO ' . AppConfig::TABLE_ROLE_PERMISSIONS . ' (role_id, perm_key) VALUES (?, ?)')->execute([$role, $perm]);
    }

    private function permsOf(int $role): array
    {
        return $this->pdo->query('SELECT perm_key FROM ' . AppConfig::TABLE_ROLE_PERMISSIONS . ' WHERE role_id = ' . $role)->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function testCycleDetectionCatchesTransitiveLoop(): void
    {
        $this->addRule('a', 'b');
        $this->addRule('b', 'c');
        $this->assertTrue($this->svc()->wouldCreateImpliedCycle('c', 'a'), 'c→a 应经 c→b→a 成环');
        $this->assertFalse($this->svc()->wouldCreateImpliedCycle('a', 'b'), '已存在规则不应判为新环');
        $this->assertFalse($this->svc()->wouldCreateImpliedCycle('x', 'a'), '无环路径不应误判');
    }

    public function testSelfRuleIsCycle(): void
    {
        $this->assertTrue($this->svc()->wouldCreateImpliedCycle('a', 'a'));
    }

    public function testPruneRemovesOnlyDerivedByDeletedRule(): void
    {
        $this->addRule('a', 'b');
        $this->addRole(1);
        $this->addPerm(1, 'a');
        $this->addPerm(1, 'b');
        $cleaned = $this->svc()->pruneImpliedPermissionForDeletedRule('a', 'b');
        $this->assertSame(1, $cleaned);
        $this->assertSame(['a'], $this->permsOf(1));
    }

    public function testPruneKeepsExplicitGrant(): void
    {
        $this->addRule('x', 'y');
        $this->addRole(1);
        $this->addPerm(1, 'b');
        $cleaned = $this->svc()->pruneImpliedPermissionForDeletedRule('x', 'y');
        $this->assertSame(0, $cleaned);
        $this->assertSame(['b'], $this->permsOf(1));
    }

    public function testMergeUnmanagedPermissionsPreservesExistingKeysCallerLacks(): void
    {
        $service = $this->svc();
        $merged = $service->mergeUnmanagedPermissions(
            [AppConfig::PERM_CI_USERS_MANAGE_ADMIN, AppConfig::PERM_CI_USERS_LIST],
            [AppConfig::PERM_CI_SYSTEM_SETUP, AppConfig::PERM_CI_SETTINGS, AppConfig::PERM_CI_USERS_MANAGE_ADMIN],
            [AppConfig::PERM_CI_USERS_MANAGE_ADMIN, AppConfig::PERM_CI_USERS_LIST, AppConfig::PERM_CI_USERS_MANAGE]
        );
        $this->assertEqualsCanonicalizing(
            [AppConfig::PERM_CI_USERS_MANAGE_ADMIN, AppConfig::PERM_CI_USERS_LIST, AppConfig::PERM_CI_SYSTEM_SETUP, AppConfig::PERM_CI_SETTINGS],
            $merged,
            '角色管理员保存角色时应保留其无权管理的既有系统设置页权限，且可剔除自己有权管理的权限'
        );
    }

    public function testMergeUnmanagedPermissionsAllowsRemovingOwnedExistingKeys(): void
    {
        $service = $this->svc();
        $merged = $service->mergeUnmanagedPermissions(
            [AppConfig::PERM_CI_USERS_MANAGE_ADMIN],
            [AppConfig::PERM_CI_USERS_MANAGE_ADMIN, AppConfig::PERM_CI_USERS_LIST, AppConfig::PERM_CI_SYSTEM_SETUP],
            [AppConfig::PERM_CI_USERS_MANAGE_ADMIN, AppConfig::PERM_CI_USERS_LIST]
        );
        $this->assertEqualsCanonicalizing(
            [AppConfig::PERM_CI_USERS_MANAGE_ADMIN, AppConfig::PERM_CI_SYSTEM_SETUP],
            $merged,
            '调用者有权管理的既有权限被移除后不应保留，无权管理的权限仍保留'
        );
    }

    public function testResolveNonSuperAdminPermissionsKeepsExistingUnmanagedSubmittedKey(): void
    {
        $service = $this->svc();
        $resolved = $service->resolveNonSuperAdminPermissions(
            [AppConfig::PERM_CI_SETTINGS],
            [AppConfig::PERM_CI_SYSTEM_SETUP, AppConfig::PERM_CI_SETTINGS],
            [AppConfig::PERM_CI_USERS_MANAGE_ADMIN, AppConfig::PERM_CI_USERS_MANAGE]
        );
        $this->assertEqualsCanonicalizing(
            [AppConfig::PERM_CI_SYSTEM_SETUP, AppConfig::PERM_CI_SETTINGS],
            $resolved,
            '真实表单会提交角色既有且可见的上级权限，应判定为非越权并保留无权管理的既有权限'
        );
    }

    public function testResolveNonSuperAdminPermissionsRejectsNewUnheldKey(): void
    {
        $service = $this->svc();
        $resolved = $service->resolveNonSuperAdminPermissions(
            [AppConfig::PERM_CI_SETTINGS, AppConfig::PERM_CI_SYSTEM],
            [AppConfig::PERM_CI_SYSTEM_SETUP, AppConfig::PERM_CI_SETTINGS],
            [AppConfig::PERM_CI_USERS_MANAGE_ADMIN]
        );
        $this->assertNull($resolved, '提交不含既有权限且调用者未持有的键应判定为越权');
    }
}
