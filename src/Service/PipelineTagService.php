<?php

namespace App\Service;

use App\Config\AppConfig;
use App\Helper\Log;
use App\Service\Registry\RegistryProviderInterface;

/**
 * Pipeline artifact 的镜像仓库校验与清理服务。
 *
 * ci_pipeline_artifacts 是唯一权威数据来源。
 */
class PipelineTagService
{
    private \PDO $pdo;
    private ?RegistryProviderInterface $registry;

    public function __construct(\PDO $pdo, ?RegistryProviderInterface $registry = null)
    {
        $this->pdo = $pdo;
        $this->registry = $registry;
    }

    /**
     * 全表清理：删除镜像仓库中已不存在的 artifact/tag 记录。
     *
     * @return array{deleted:int,checked:int,unreachable:int,unverifiable:int}
     */
    public function cleanupStaleTags(): array
    {
        $stat = ['deleted' => 0, 'checked' => 0, 'unreachable' => 0, 'unverifiable' => 0];

        if (!$this->registry) {
            return $stat;
        }

        try {
            $rows = $this->pdo->query(
                'SELECT provider, project_id, pipeline_iid, tag, repository '
                . 'FROM ' . AppConfig::TABLE_PIPELINE_ARTIFACTS
            )->fetchAll();
        } catch (\Throwable $e) {
            Log::exception($e);
            return $stat;
        }

        if (!$rows) {
            return $stat;
        }

        $repoCache = [];
        $staleKeys = [];

        foreach ($rows as $r) {
            $registryRepo = (string) ($r['repository'] ?? '');
            $tag          = (string) ($r['tag'] ?? '');
            if ($registryRepo === '' || $tag === '') {
                $stat['unverifiable']++;
                continue;
            }

            if (!array_key_exists($registryRepo, $repoCache)) {
                try {
                    $tags = $this->registry->getTags($registryRepo);
                    $repoCache[$registryRepo] = !isset($tags['error']) ? $tags : null;
                } catch (\Throwable $e) {
                    Log::exception($e);
                    $repoCache[$registryRepo] = null;
                }
            }

            $validTags = $repoCache[$registryRepo];
            if ($validTags === null) {
                $stat['unreachable']++;
                continue;
            }
            $stat['checked']++;
            if (!in_array($tag, $validTags, true)) {
                $staleKeys[] = [
                    'provider'     => (string) $r['provider'],
                    'project_id'   => (string) $r['project_id'],
                    'pipeline_iid' => (int) $r['pipeline_iid'],
                ];
            }
        }

        if (!empty($staleKeys)) {
            try {
                $this->pdo->beginTransaction();
                $artifactStmt = $this->pdo->prepare(
                    'DELETE FROM ' . AppConfig::TABLE_PIPELINE_ARTIFACTS
                    . ' WHERE provider = ? AND project_id = ? AND pipeline_iid = ?'
                );
                foreach ($staleKeys as $key) {
                    $artifactStmt->execute([$key['provider'], $key['project_id'], $key['pipeline_iid']]);
                    $deleted = $artifactStmt->rowCount();
                    if ($deleted > 0) {
                        $stat['deleted'] += $deleted;
                    }
                }
                $this->pdo->commit();
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                Log::exception($e);
            }
        }

        return $stat;
    }

    /**
     * 回填：把 ci_build_tag_cache 中日志推导出的 tag（source='log'）经镜像仓库校验存在后，
     * 提升写入 ci_pipeline_artifacts；该 (provider, project_id, pipeline_iid) 尚无 tag
     * 或 digest 不同时更新，已有非空 tag 且 digest 相同则跳过。同名 tag 内容变化时允许刷新 digest。
     *
     * 信任边界：只有镜像仓库明确返回该 tag 存在才会写入，故回填数据与 registry-sync 同信任级。
     *
     * @return array{promoted:int,checked:int,unreachable:int,unverifiable:int,skipped:int}
     */
    public function backfillTagsFromBuildLog(): array
    {
        $stat = ['promoted' => 0, 'checked' => 0, 'unreachable' => 0, 'unverifiable' => 0, 'skipped' => 0];

        if (!$this->registry) {
            return $stat;
        }

        try {
            $rows = $this->pdo->query(
                'SELECT project_key, provider, project_id, pipeline_id, tag, repository, digest, status '
                . 'FROM ' . AppConfig::TABLE_BUILD_TAG_CACHE
                . " WHERE source = 'log' AND tag != '' AND provider != '' AND project_id != '' AND repository != ''"
                . " AND (status = 'success' OR status = '')"
            )->fetchAll();
        } catch (\Throwable $e) {
            Log::exception($e);
            return $stat;
        }

        if (!$rows) {
            return $stat;
        }

        $artifactSvc = new PipelineArtifactService($this->pdo);
        $tagCache = [];
        $detailCache = [];

        foreach ($rows as $r) {
            $provider     = (string) $r['provider'];
            $projectId    = (string) $r['project_id'];
            $pipelineIid  = (int) $r['pipeline_id'];
            $projectKey   = (string) ($r['project_key'] ?? '');
            $tag          = (string) ($r['tag'] ?? '');
            $repo         = (string) ($r['repository'] ?? '');
            $cacheDigest  = (string) ($r['digest'] ?? '');

            if ($provider === '' || $projectId === '' || $pipelineIid <= 0 || $tag === '' || $repo === '') {
                $stat['unverifiable']++;
                continue;
            }

            try {
                $identity = new PipelineIdentity($provider, $projectId, $pipelineIid);
            } catch (\InvalidArgumentException $e) {
                $stat['unverifiable']++;
                continue;
            }

            if (!array_key_exists($repo, $tagCache)) {
                try {
                    $tags = $this->registry->getTags($repo);
                    $tagCache[$repo] = !isset($tags['error']) ? $tags : null;
                } catch (\Throwable $e) {
                    Log::exception($e);
                    $tagCache[$repo] = null;
                }
            }

            $validTags = $tagCache[$repo];
            if ($validTags === null) {
                $stat['unreachable']++;
                continue;
            }
            $stat['checked']++;
            if (!in_array($tag, $validTags, true)) {
                continue;
            }

            // 以仓库当前 digest 为准（解析不到才回退日志缓存的 digest）
            $repoDigest = $this->resolveTagDigest($repo, $tag, $detailCache);
            $digest = $repoDigest !== '' ? $repoDigest : $cacheDigest;

            // 已有非空 tag 且 digest 相同才跳过；tag 缺失或 digest 不同（同名 tag 内容已变）则更新
            $existing = $artifactSvc->find($identity);
            if ($existing) {
                $existingTag = trim((string) ($existing['tag'] ?? ''));
                $existingDigest = trim((string) ($existing['digest'] ?? ''));
                if ($existingTag !== '' && $existingDigest === $digest) {
                    $stat['skipped']++;
                    continue;
                }
            }

            try {
                $res = $artifactSvc->record($identity, $projectKey, $tag, $repo, '', null, null, $digest);
                if ($res['written']) {
                    $stat['promoted']++;
                }
            } catch (\Throwable $e) {
                Log::exception($e);
            }
        }

        return $stat;
    }

    /**
     * 从镜像仓库解析某 tag 的 digest，供回填兜底时一并补 digest。
     * 按仓库缓存 getTagDetails 结果避免同仓库重复拉取；Harbor v1 / 仓库无此 tag 时返回空串。
     *
     * @param array<string,mixed> $detailCache
     */
    private function resolveTagDigest(string $repo, string $tag, array &$detailCache): string
    {
        if ($this->registry === null) {
            return '';
        }
        if (!array_key_exists($repo, $detailCache)) {
            try {
                $details = $this->registry->getTagDetails($repo);
                $detailCache[$repo] = !isset($details['error']) ? $details : null;
            } catch (\Throwable $e) {
                Log::exception($e);
                $detailCache[$repo] = null;
            }
        }
        $details = $detailCache[$repo];
        if (!is_array($details)) {
            return '';
        }
        foreach ($details as $d) {
            if (!is_array($d)) {
                continue;
            }
            $name = (string) ($d['name'] ?? $d['tag'] ?? '');
            if ($name === $tag) {
                return trim((string) ($d['digest'] ?? ''));
            }
        }
        return '';
    }
}
