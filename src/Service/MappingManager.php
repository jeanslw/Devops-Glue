<?php

namespace App\Service;

use App\Config\AppConfig;
use App\Exceptions\ApiException;

/**
 * 统一映射层 —— ci_job_git_map 的全部读/写/过滤，以及构建 provider 启用状态判定集中于此。
 *
 * 从 AppConfig 迁入的持久化职责：allMaps/saveMaps/deleteMap（原 getJobGitMap 等）。
 * 构建模式/custom_push 等 DB 开关委托 {@see AppSettingRepository}。
 */
class MappingManager
{
    public function __construct(
        private AppSettingRepository $appSettings,
        private \PDO $pdo
    ) {
    }

    /**
     * 当前启用的拉取式构建 provider 集合（数据库为唯一来源）
     *
     * @return list<string>
     */
    public function activeBuildProviders(): array
    {
        return $this->appSettings->getBuildModes();
    }

    /** 是否启用了某类 Provider */
    public function hasJenkins(): bool
    {
        return in_array(AppConfig::PROVIDER_JENKINS, $this->activeBuildProviders(), true);
    }

    public function hasGitlabCi(): bool
    {
        return in_array(AppConfig::PROVIDER_GITLAB_CI, $this->activeBuildProviders(), true);
    }

    public function hasGiteaCi(): bool
    {
        return in_array(AppConfig::PROVIDER_GITEA_CI, $this->activeBuildProviders(), true);
    }

    public function hasGithubActions(): bool
    {
        return in_array(AppConfig::PROVIDER_GITHUB_ACTIONS, $this->activeBuildProviders(), true);
    }

    public function hasCustomPush(): bool
    {
        return $this->appSettings->getCustomPushEnabled();
    }

    // ── 持久化（原 AppConfig::getJobGitMap/saveJobGitMap/deleteJobGitMap） ──

    /**
     * 全量映射（含 inactive/pending），按 job_name 排序
     *
     * @return array<int,array<string,mixed>>
     */
    public function allMaps(): array
    {
        return $this->pdo
            ->query("SELECT * FROM " . AppConfig::TABLE_JOB_GIT_MAP . " ORDER BY job_name")
            ->fetchAll();
    }

    /**
     * 单行写入：只动这一条映射，不触碰其他行。
     *
     * 管理页的新增/编辑走这里，避免「读全表 → 改一条 → 全量回写」在并发下互相覆盖。
     *
     * @param array<string,mixed> $row
     */
    public function saveMap(array $row): void
    {
        if (empty($row['job_name'])) {
            return;
        }
        $this->pdo
            ->prepare($this->upsertSql())
            ->execute($this->rowValues($row));
    }

    /**
     * 批量覆盖保存：upsert 传入行，并删除 DB 中存在但本次未提交的行。
     *
     * 只用于批量变更（自动发现、provider 关闭时批量降 pending）；单行变更请用 {@see saveMap()}。
     *
     * @param array<int,array<string,mixed>> $data
     */
    public function saveMaps(array $data): void
    {
        $rows = array_values(array_filter($data, fn($row) => !empty($row['job_name'])));
        if ($rows === []) {
            throw new \InvalidArgumentException('saveMaps: empty data does not clear the whole table');
        }

        // 调用方可能已在事务里（如平台接入更新），只在自己开启时才提交/回滚
        $own = !$this->pdo->inTransaction();
        if ($own) {
            $this->pdo->beginTransaction();
        }
        try {
            $stmt = $this->pdo->prepare($this->upsertSql());
            foreach ($rows as $row) {
                $stmt->execute($this->rowValues($row));
            }

            $names        = array_column($rows, 'job_name');
            $placeholders = implode(',', array_fill(0, count($names), '?'));
            $this->pdo
                ->prepare("DELETE FROM " . AppConfig::TABLE_JOB_GIT_MAP . " WHERE job_name NOT IN ({$placeholders})")
                ->execute($names);

            if ($own) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own) {
                try {
                    $this->pdo->rollBack();
                } catch (\Throwable $rollbackError) {
                    // 事务已被数据库自行回滚，忽略
                }
            }
            throw $e;
        }
    }

    private function upsertSql(): string
    {
        $cols = 'job_name,git_platform,build_provider,git_remote,project_id,web_url,'
            . 'current_path,registry_repository,api_version,status';
        return Database::sqlUpsert(AppConfig::TABLE_JOB_GIT_MAP, $cols, '?,?,?,?,?,?,?,?,?,?');
    }

    /**
     * @param array<string,mixed> $row
     * @return list<mixed>
     */
    private function rowValues(array $row): array
    {
        return [
            $row['job_name'],
            $row['git_platform'] ?? null,


            $row['build_provider'] ?? null,
            $row['git_remote'] ?? null,
            $row['project_id'] ?? null,
            $row['web_url'] ?? null,
            $row['current_path'] ?? null,
            $row['registry_repository'] ?? null,
            $row['api_version'] ?? null,
            $row['status'] ?? AppConfig::STATUS_ACTIVE,
        ];
    }

    /**
     * 事务性重命名映射。主键 UPDATE 本身参与唯一约束：目标名已存在时数据库直接拒绝，
     * 不依赖「先 SELECT 再 REPLACE」的竞态检查（后者在并发下会静默覆盖已有映射）。
     *
     * @param array<string,mixed> $newRow 已合并好的新行（job_name 为新名）
     * @return string 'ok' | 'not_found' | 'conflict' | 'invalid'
     */
    public function renameMap(string $oldName, array $newRow): string
    {
        $oldName = trim($oldName);
        $newName = trim((string)($newRow['job_name'] ?? ''));
        if ($oldName === '' || $newName === '') {
            return 'invalid';
        }
        $own = !$this->pdo->inTransaction();
        if ($own) {
            $this->pdo->beginTransaction();
        }
        $rollback = function () use ($own): void {
            if (!$own || !$this->pdo->inTransaction()) {
                return;
            }
            try {
                $this->pdo->rollBack();
            } catch (\Throwable $e) {
                // 事务已被数据库自行回滚，忽略
            }
        };
        try {
            $stmt = $this->pdo->prepare(
                'SELECT 1 FROM ' . AppConfig::TABLE_JOB_GIT_MAP . ' WHERE job_name = ?'
            );
            $stmt->execute([$oldName]);
            if ($stmt->fetchColumn() === false) {
                $rollback();
                return 'not_found';
            }
            try {
                if ($newName !== $oldName) {
                    // 主键 UPDATE 由数据库保证唯一性：目标已存在直接抛异常。
                    $this->pdo->prepare(
                        'UPDATE ' . AppConfig::TABLE_JOB_GIT_MAP . ' SET job_name = ? WHERE job_name = ?'
                    )->execute([$newName, $oldName]);
                }
                $this->pdo->prepare($this->updateRowSql())->execute($this->rowValuesWithoutName($newRow));
            } catch (\PDOException $e) {
                if ($this->isDuplicateKeyError($e)) {
                    $rollback();
                    return 'conflict';
                }
                throw $e;
            }
            if ($own) {
                $this->pdo->commit();
            }
            return 'ok';
        } catch (\Throwable $e) {
            $rollback();
            throw $e;
        }
    }

    private function updateRowSql(): string
    {
        return 'UPDATE ' . AppConfig::TABLE_JOB_GIT_MAP . ' SET git_platform = ?, build_provider = ?,'
            . ' git_remote = ?, project_id = ?, web_url = ?, current_path = ?,'
            . ' registry_repository = ?, api_version = ?, status = ? WHERE job_name = ?';
    }

    /**
     * @param array<string,mixed> $row
     * @return list<mixed>
     */
    private function rowValuesWithoutName(array $row): array
    {
        $values = $this->rowValues($row);
        array_shift($values);
        $values[] = $row['job_name'];
        return $values;
    }

    private function isDuplicateKeyError(\PDOException $e): bool
    {
        if ((int)($e->errorInfo[1] ?? 0) === 1062) {
            return true; // MySQL duplicate entry
        }
        $msg = $e->getMessage();
        return str_contains($msg, 'UNIQUE constraint failed') || str_contains($msg, 'Duplicate entry');
    }

    /** 单条删除映射 */
    public function deleteMap(string $jobName): void
    {
        $this->pdo
            ->prepare("DELETE FROM " . AppConfig::TABLE_JOB_GIT_MAP . " WHERE job_name = ?")
            ->execute([$jobName]);
    }

    // ── 全量查询（过滤禁用 + 模式筛选） ──

    /**
     * 返回当前启用集合下活跃的映射条目（custom_push 独立开关，开启时一并保留）
     *
     * @return array<int,array<string,mixed>>
     */
    public function activeMaps(): array
    {
        $maps = $this->allMaps();
        $maps = array_filter($maps, fn($m) => ($m['status'] ?? AppConfig::STATUS_ACTIVE) === AppConfig::STATUS_ACTIVE);

        $enabled = $this->activeBuildProviders();
        $cpEnabled = $this->hasCustomPush();

        $maps = array_filter($maps, function ($m) use ($enabled, $cpEnabled) {
            $bp = (string) ($m['build_provider'] ?? '');
            if ($bp === '') {
                return true;
            }
            if (in_array($bp, $enabled, true)) {
                return true;
            }
            return $cpEnabled && $bp === AppConfig::PROVIDER_CUSTOM_PUSH;
        });
        return array_values($maps);
    }

    /**
     * 返回当前模式下的 Job 名称列表
     *
     * @return array<int,mixed>
     */
    public function activeJobNames(): array
    {
        return array_map(fn($m) => $m['job_name'], $this->activeMaps());
    }

    /**
     * 返回活跃条目使用的 Git 平台清单
     *
     * @return array<int,string>
     */
    public function usedGitPlatforms(): array
    {
        $platforms = [];
        foreach ($this->activeMaps() as $m) {
            $p = $m['git_platform'] ?? '';
            if ($p && !in_array($p, $platforms)) {
                $platforms[] = $p;
            }
        }
        return $platforms;
    }

    // ── 单项解析 ──

    /**
     * 按项目路径解析 CI 系统 + 项目 ID
     * @return array{provider: string, projectId: string}
     */
    public function resolveProject(string $projectPath): array
    {


        $projectPath = trim($projectPath);

        $row = $this->resolveMapRow($projectPath);
        if ($row === null) {
            if ($this->hasExplicitMapRow($projectPath)) {
                throw new ApiException('This path has a disabled mapping; direct fallback is disabled', 400, null, 'api.mapping_disabled');
            }
            if (!in_array(AppConfig::PROVIDER_JENKINS, $this->activeBuildProviders(), true)) {
                throw new ApiException('No mapping matched and Jenkins is disabled (no direct connection), so the build source cannot be determined', 400, null, 'api.build_source_undetermined');
            }
            return ['provider' => AppConfig::PROVIDER_JENKINS, 'projectId' => $projectPath];
        }
        return $this->resolveMap($projectPath, $row);
    }

    /**
     * 该路径是否存在任何状态的映射记录（不限于 active）。
     *
     * @param string $projectPath
     * @return bool
     */
    private function hasExplicitMapRow(string $projectPath): bool
    {
        $projectPath = trim($projectPath);
        foreach ($this->allMaps() as $m) {
            $job = trim((string)($m['job_name'] ?? ''));
            $cp  = trim((string)($m['current_path'] ?? ''));
            if (($job !== '' && $job === $projectPath) || ($cp !== '' && $cp === $projectPath)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 按项目路径解析命中的映射行 —— canonical 解析的唯一入口。
     *
     * 凡是「按 path 取映射」的调用方都必须走这里，不要各自遍历 allMaps()：
     * 各自循环容易写成「job_name / current_path 任一命中即取」，与这里的优先级不同，
     * 在跨映射撞名（A.current_path === B.job_name）时会命中不同的行，
     * 导致一次请求里 harbor 仓库取自 A、pipeline 身份取自 B 的错配。
     *
     * @return array<string,mixed>|null 命中的映射行；未命中返回 null
     */
    public function resolveMapRow(string $projectPath): ?array
    {

        $projectPath = trim($projectPath);






        // job_name 是稳定主键：即使对应 provider 当前关闭，也要能解析到该行以便只读查询历史；
        // current_path 则按当前启用集合解析（第二循环用 activeMaps），这是既有明确语义。
        foreach ($this->allMaps() as $m) {
            if (($m['status'] ?? AppConfig::STATUS_ACTIVE) !== AppConfig::STATUS_ACTIVE) {
                continue;
            }
            $job = trim((string) ($m['job_name'] ?? ''));
            if ($job !== '' && $job === $projectPath) {
                return $m;
            }
        }


        foreach ($this->activeMaps() as $m) {
            $cp = trim((string) ($m['current_path'] ?? ''));
            if ($cp !== '' && $cp === $projectPath) {
                return $m;
            }
        }

        return null;
    }

    /**
     * 将命中的映射行解析为 [provider, projectId]。
     * projectId 按 provider 归一化：gitlab_ci 取数字 project_id；jenkins 取 job_name（Job 路径）；
     * 其余（custom_push / gitea_ci / github_actions）取 job_name（缺失时用 current_path），使 job_name 与 current_path 指向同一条映射。
     *
     * @param array<string,mixed> $m
     * @return array{provider: string, projectId: string}
     */
    private function resolveMap(string $projectPath, array $m): array
    {
        $provider = self::requireProvider($m);

        return ['provider' => $provider, 'projectId' => self::canonicalProjectId($m, $projectPath, $provider)];
    }

    /**
     * 取映射行声明的构建源；未指定（NULL / 空串）一律拒绝，不做任何兜底。
     *
     * 不兜底的理由：CI 源已不止一种，从「空」推断不出用户想用哪条。历史上曾兜底成 jenkins，
     * 那时 jenkins 是唯一 CI；现在它只是可选项之一，静默兜底会把构建发到用户没选的 CI 上。
     * 未指定就是配置缺失，明确报错让调用方补全，好过替他猜一个。
     *
     * @param array<string,mixed> $row 命中的映射行（resolveMapRow 的返回）
     */
    public static function requireProvider(array $row): string
    {
        $provider = trim((string) ($row['build_provider'] ?? ''));
        if ($provider === '') {
            throw new ApiException('This mapping has no build_provider (build source), so the CI cannot be determined; specify it on the mapping', 400, null, 'api.mapping_no_build_provider');
        }
        return $provider;
    }

    /**
     * 把一条映射行归一成调外部 CI API 用的 project_id —— 归一化规则的唯一定义处。
     *
     * 规则（历史行为，勿在别处重写一遍）：
     *   gitlab_ci：数字 project_id（缺失时回落 fallback）
     *   jenkins  ：job_name（Jenkins Job 路径，不是 git 路径），缺失时回落
     *   其余（custom_push / gitea_ci / github_actions）：job_name，current_path 兜底，最后回落
     *
     * @param array<string,mixed> $row 命中的映射行（resolveMapRow 的返回）
     * @param string $fallback job_name / current_path 都缺失时的兜底（通常传原始 path）
     * @param string $provider 已解析的构建源（requireProvider() 的返回值，保证非空）
     */
    public static function canonicalProjectId(array $row, string $fallback, string $provider): string
    {
        $job = trim((string) ($row['job_name'] ?? ''));
        $cp  = trim((string) ($row['current_path'] ?? ''));

        if ($provider === AppConfig::PROVIDER_GITLAB_CI && !empty($row['project_id'])) {
            return (string) $row['project_id'];
        }
        if ($provider === AppConfig::PROVIDER_JENKINS) {
            return $job !== '' ? $job : $fallback;
        }

        return $job !== '' ? $job : ($cp !== '' ? $cp : $fallback);
    }

    /**
     * 将项目路径 + pipeline IID 归一成 Glue 内部唯一 Pipeline Identity。
     * 所有持久化层应优先使用此 identity，而不是自行拼接 provider/project key。
     */
    public function pipelineIdentity(string $projectPath, int $pipelineIid): PipelineIdentity
    {
        $resolved = $this->resolveProject($projectPath);
        return new PipelineIdentity($resolved['provider'], $resolved['projectId'], $pipelineIid);
    }

    /**
     * 读拓扑缓存；命中返回数组，未命中/异常返回 null。
     *
     * @return array<mixed>|null
     */
    public function getCachedMapList(string $cacheKey): ?array
    {
        try {
            $stmt = $this->pdo->prepare("SELECT value FROM " . AppConfig::TABLE_CACHE . " WHERE cache_key = ? AND expires_at > ?");
            $stmt->execute([$cacheKey, time()]);
            $row = $stmt->fetch();
            if ($row) {
                $data = json_decode($row['value'], true);
                if (is_array($data)) {
                    return $data;
                }
            }
        } catch (\Exception $e) {
            \App\Helper\Log::exception($e);
        }
        return null;
    }

    /**
     * 写拓扑缓存（upsert）。
     *
     * @param array<mixed> $data
     */
    public function cacheMapList(string $cacheKey, array $data, int $ttlSeconds = 30): void
    {
        try {
            $sql = Database::sqlUpsert(AppConfig::TABLE_CACHE, 'cache_key, value, expires_at', '?, ?, ?');
            $this->pdo->prepare($sql)->execute([$cacheKey, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), time() + $ttlSeconds]);
        } catch (\Exception $e) {
        }
    }

    /** 清除拓扑缓存（映射变更后调用）。 */
    public function invalidateMapListCache(): void
    {
        try {
            $this->pdo->prepare("DELETE FROM " . AppConfig::TABLE_CACHE . " WHERE cache_key LIKE ?")
                ->execute([AppConfig::CACHE_KEY_MAP_LIST_PREFIX . '%']);
        } catch (\Exception $e) {
        }
    }

    /**
     * 健康静态数据的映射统计卡片。
     *
     * @return array{total_maps:int, active_maps:int, git_platforms:int, harbor_repos:int}
     */
    public function healthStats(): array
    {
        $stats = ['total_maps' => 0, 'active_maps' => 0, 'git_platforms' => 0, 'harbor_repos' => 0];
        try {
            $stats['total_maps'] = (int)$this->pdo->query("SELECT count(*) FROM " . AppConfig::TABLE_JOB_GIT_MAP)->fetchColumn();
            $stmt = $this->pdo->prepare("SELECT count(*) FROM " . AppConfig::TABLE_JOB_GIT_MAP . " WHERE status = ?");
            $stmt->execute([AppConfig::STATUS_ACTIVE]);
            $stats['active_maps'] = (int)$stmt->fetchColumn();
            $stats['git_platforms'] = (int)$this->pdo->query("SELECT count(DISTINCT git_platform) FROM " . AppConfig::TABLE_JOB_GIT_MAP . " WHERE git_platform IS NOT NULL AND git_platform != ''")->fetchColumn();
            $stats['harbor_repos'] = (int)$this->pdo->query("SELECT count(DISTINCT registry_repository) FROM " . AppConfig::TABLE_JOB_GIT_MAP . " WHERE registry_repository IS NOT NULL AND registry_repository != ''")->fetchColumn();
        } catch (\Exception $e) {
        }
        return $stats;
    }
}
