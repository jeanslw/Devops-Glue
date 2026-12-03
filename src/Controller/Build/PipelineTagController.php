<?php

declare(strict_types=1);

namespace App\Controller\Build;

use App\Config\AppConfig;
use App\Service\AppSettingRepository;
use App\Service\Build\BuildProviderRegistry;
use App\Service\Build\BuildStatus;
use App\Service\BuildTagCacheRepository;
use App\Service\I18nService;
use App\Service\MappingManager;
use App\Service\OperationLogRepository;
use App\Service\PipelineArtifactService;
use App\Service\PipelineTagService;
use App\Service\Settings;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * pipeline 到镜像 tag 的查询与日志兜底懒解析。
 */
final class PipelineTagController extends BaseBuildController
{
    public function __construct(
        I18nService $i18n,
        Settings $config,
        MappingManager $mapping,
        OperationLogRepository $operationLog,
        private BuildProviderRegistry $registry,
        private AppSettingRepository $appSettings,
        private PipelineTagService $pipelineTags,
        private PipelineArtifactService $artifacts,
        private BuildTagCacheRepository $buildTagCache
    ) {
        parent::__construct($i18n, $config, $mapping, $operationLog);
    }

    /**
     * GET /api/build/{path}/tag?pipeline=10 — 查 pipeline 对应的 tag
     *
     * @param array<string,string> $args
     */
    public function tagQuery(Request $request, Response $response, array $args): Response
    {
        $this->initAuthFromRequest($request);
        if ($resp = $this->requirePermission($response, AppConfig::PERM_CI_BUILD_RECORDS_PULL)) {
            return $resp;
        }

        $path     = $args['path'] ?? '';
        $pipeline = $request->getQueryParams()['pipeline'] ?? '';

        $tags  = $this->loadPipelineTags();
        $entry = $tags[$path] ?? [];

        // 只合并 canonical 映射自身的别名（job_name / current_path），
        // 不再遍历 allMaps() 合并任意撞名映射的 Tag。
        $mappedRow = $this->mapping->resolveMapRow($path);
        if ($mappedRow) {
            foreach (['job_name', 'current_path'] as $f) {
                $alias = trim((string)($mappedRow[$f] ?? ''));
                if ($alias !== '' && $alias !== $path) {
                    // 精确 path 的结果优先，别名只补足缺失键；
                    // PHP 数组 + 保留左侧，所以 $entry 必须在左。
                    $entry = $entry + ($tags[$alias] ?? []);
                }
            }
        }
        $tagInfo = $pipeline ? ($entry[$pipeline] ?? null) : null;
        $tag     = is_array($tagInfo) ? ($tagInfo['tag'] ?? '') : $tagInfo;
        $repo    = is_array($tagInfo) ? ($tagInfo['registry'] ?? '') : '';
        $status  = is_array($tagInfo) ? ($tagInfo['status'] ?? '') : '';

        if ($pipeline && !$tag) {
            if (($request->getQueryParams()['format'] ?? 'raw') === 'raw') {
                return $this->output($response, [], $request);
            }

            $resolved = $this->mapping->resolveProject($path);
            return $this->output($response, [
                'build_provider' => $resolved['provider'],
                'project_id'     => $resolved['projectId'],
                'pipeline'       => $pipeline,
                'tag'            => null,
                'all'            => null,
            ], $request);
        }

        if ($pipeline && ($request->getQueryParams()['format'] ?? 'raw') === 'raw') {
            return $this->output($response, $repo ? [$repo . ':' . $tag] : [$tag], $request);
        }

        [$provider, $projectId] = $this->resolve($path);
        return $this->output($response, [
            'build_provider' => $provider,
            'project_id'     => $projectId,
            'pipeline'       => $pipeline ?: null,
            'tag'            => $tag,
            'status'         => $status,
            'registry_repository' => $repo,
            'all'            => $pipeline ? null : $entry,
        ], $request);
    }

    /**
     * 镜像 Tag 的日志兜底懒解析：遍历 jobs 日志提取 tag 并写 ci_build_tag_cache；force=1 跳过缓存重解析。
     *
     * @param array<string,string> $args
     */
    public function resolveTag(Request $request, Response $response, array $args): Response
    {
        $this->initAuthFromRequest($request);
        // resolve-tag 会写 ci_build_tag_cache：API token 已被 ApiScopeResolver 限定为
        // build.write（注入 ci.trigger）；后台登录态只读用户只有 ci.build-records.pull。
        // 两者任一放行，避免收紧 scope 后把后台只读用户的「刷新 tag」按钮打回 403。
        if (
            !$this->hasPermission(AppConfig::PERM_CI_TRIGGER)
            && !$this->hasPermission(AppConfig::PERM_CI_BUILD_RECORDS_PULL)
        ) {
            return $this->jsonError($response, 'auth.forbidden', 403);
        }

        $path       = $args['path'] ?? '';
        $pipelineId = (int) ($args['id'] ?? 0);
        $parsedBody = $request->getParsedBody();
        $body       = is_array($parsedBody) ? $parsedBody : [];
        $sha        = trim((string) ($body['sha'] ?? ''));
        $force      = (bool) ($body['force'] ?? false);
        if ($pipelineId <= 0) {
            return $this->jsonError($response, $this->__('build.resolve_tag_missing_id'), 400);
        }

        [$provider, $projectId] = $this->resolve($path);
        if (!$this->registry->isRegistered($provider)) {
            return $this->jsonError($response, $this->__('build.provider_not_configured', ['{provider}' => $provider]), 400);
        }

        // canonical 解析：与 $this->resolve($path) 保持同一条 active 映射，
        // 不再遍历 allMaps()（跨映射撞名会取到另一条映射的 registry_repository）。
        $mappedRow = $this->mapping->resolveMapRow($path);
        $registryRepo = $mappedRow ? trim((string)($mappedRow['registry_repository'] ?? '')) : '';
        if ($registryRepo === '') {
            return $this->output($response, ['tag' => '', 'resolved' => false, 'reason' => 'no_repository'], $request);
        }

        if (!$force && $sha !== '') {
            try {
                $cached = $this->buildTagCache->findTag($provider, $projectId, (string) $pipelineId);
                if ($cached !== null) {
                    return $this->output($response, ['tag' => $cached['tag'], 'digest' => $cached['digest'], 'resolved' => true, 'cached' => true], $request);
                }
            } catch (\Throwable $e) {
                \App\Helper\Log::exception($e);
            }
        }

        $keyword = $this->appSettings->getTagLogKeyword();
        $tag = '';
        $digest = '';
        $matchedJob = [];
        try {
            $p = $this->registry->create($provider);
            $jobs = $p->getJobs($projectId, $pipelineId);
            foreach ($jobs as $j) {
                $jobId = (int) ($j['id'] ?? 0);
                if ($jobId <= 0) {
                    continue;
                }
                $trace = (string) $p->getJobTrace($projectId, $jobId);
                $parsed = $this->extractTagFromTrace($trace, $registryRepo, $keyword, $pipelineId);
                if ($parsed['tag'] !== '') {
                    $tag = $parsed['tag'];
                    $digest = $parsed['digest'];
                    $matchedJob = $j;
                    break;
                }
            }
        } catch (\Throwable $e) {
            \App\Helper\Log::exception($e);
            $tag = '';
            $digest = '';
            $matchedJob = [];
        }

        // 状态取自 CI 返回的命中 job，不再信任请求体（客户端可伪造 status=success）。
        // 未知归一为 'unknown' 而非空串：回填条件含 status = ''，空串会被当成成功。
        // 注意这是 job 级状态，非 pipeline 聚合状态；各 provider 的 getJobs() 已归一化。
        $status = BuildStatus::normalize((string) ($matchedJob['status'] ?? 'unknown'));
        // 仅当本次成功解析出 tag 才写回缓存。解析失败（CI 瞬时故障）或日志已被保留策略
        // 清理导致 $tag 为空时跳过，避免 REPLACE INTO 把缓存中已解析的 tag/digest 清空
        // （手动刷新 force=1 会跳过缓存直读，此路径尤需防护）。
        if ($sha !== '' && $tag !== '') {
            try {
                $this->buildTagCache->upsert($path, $provider, (string) $projectId, $sha, (string) $pipelineId, $tag, $registryRepo, 'log', $digest, $status);
            } catch (\Throwable $e) {
                \App\Helper\Log::exception($e);
            }
        }

        return $this->output($response, ['tag' => $tag, 'digest' => $digest, 'resolved' => true, 'cached' => false], $request);
    }

    /**
     * 从单条 job 日志提取镜像 tag 与 digest：命中推送关键字 + 项目仓库路径后，按 repo:tag 优先、-t/--tag 次之提取 tag；
     * 仅从最终选中 tag 的同一日志行提取 digest: sha256:<hex> 或 repo:tag@<digest>，避免借用其他推送段或 layer 摘要。
     *
     * @return array{tag:string,digest:string}
     */
    private function extractTagFromTrace(string $trace, string $registryRepo, string $keyword, int $pipelineId = 0): array
    {
        $trace      = (string) $trace;
        $registryRepo = trim((string) $registryRepo);
        $keyword    = trim((string) $keyword);
        if ($trace === '' || $registryRepo === '') {
            return ['tag' => '', 'digest' => ''];
        }

        if ($keyword !== '') {
            $keywords = array_values(array_filter(array_map('trim', explode('|', $keyword)), fn($k) => $k !== ''));
            if (!empty($keywords)) {
                $hit = false;
                foreach ($keywords as $kw) {
                    if (stripos($trace, $kw) !== false) {
                        $hit = true;
                        break;
                    }
                }
                if (!$hit) {
                    return ['tag' => '', 'digest' => ''];
                }
            }
        }
        if (stripos($trace, $registryRepo) === false) {
            return ['tag' => '', 'digest' => ''];
        }
        $candidates = [];
        $candidateOffsets = [];
        $quoted = preg_quote($registryRepo, '/');
        if (preg_match_all('/' . $quoted . ':([^\s\'"\\\\]+)/i', $trace, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as $i => $rawMatch) {
                $tag = $this->sanitizeTag($rawMatch[0]);
                if ($tag !== '') {
                    $candidates[] = $tag;
                    $candidateOffsets[] = $m[0][$i][1];
                }
            }
        }
        if (preg_match_all('/-(?:-tag\s+|-t\s+)([^\s]+)/i', $trace, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as $i => $rawMatch) {
                $tag = $this->sanitizeTag($rawMatch[0]);
                if ($tag !== '') {
                    $candidates[] = $tag;
                    $candidateOffsets[] = $m[0][$i][1];
                }
            }
        }
        $tag = $this->pickTag($candidates, $pipelineId);

        $digests = [];
        if ($tag !== '') {
            foreach ($candidates as $index => $candidate) {
                if ($candidate !== $tag) {
                    continue;
                }
                $offset = $candidateOffsets[$index];
                $lineStart = strrpos(substr($trace, 0, $offset), "\n");
                $lineStart = $lineStart === false ? 0 : $lineStart + 1;
                $lineEnd = strpos($trace, "\n", $offset);
                $lineEnd = $lineEnd === false ? strlen($trace) : $lineEnd;
                $line = substr($trace, $lineStart, $lineEnd - $lineStart);
                if (preg_match('/(?:^|\s)digest:\s*sha256:([0-9a-f]{64})/i', $line, $dm)) {
                    $digests['sha256:' . strtolower($dm[1])] = true;
                } elseif (preg_match('/' . $quoted . ':[A-Za-z0-9_][A-Za-z0-9._-]{0,127}@sha256:([0-9a-f]{64})/i', $line, $dm)) {
                    $digests['sha256:' . strtolower($dm[1])] = true;
                }
            }
        }
        // 同名 tag 多次推送且摘要冲突时无法可靠归属，留空后由仓库详情解析。
        $digest = count($digests) === 1 ? (string) array_key_first($digests) : '';

        return ['tag' => $tag, 'digest' => $digest];
    }

    /**
     * 从候选 tag 中优先选尾号等于当前构建编号的，避免误采上一条构建的 tag；无命中取第一条。
     *
     * @param list<string> $candidates
     */
    private function pickTag(array $candidates, int $pipelineId): string
    {
        if (empty($candidates)) {
            return '';
        }
        if ($pipelineId > 0) {
            foreach ($candidates as $tag) {
                if (preg_match('/(\d+)$/', $tag, $m) && (int) $m[1] === $pipelineId) {
                    return $tag;
                }
            }
        }
        return $candidates[0];
    }

    private function sanitizeTag(string $raw): string
    {
        $tag = trim($raw, " \t\n\r\0\x0B\"'");
        $tag = rtrim($tag, ".,;)'\"");
        if (($at = strrpos($tag, '@')) !== false) {
            $tag = substr($tag, 0, $at);
        }
        if (($pos = strrpos($tag, ':')) !== false) {
            $tag = substr($tag, $pos + 1);
        }
        if (preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]{0,127}$/', $tag) !== 1) {
            return '';
        }
        return $tag;
    }

    /**
     * @return array<string, array<string, array<string,mixed>>>
     */
    private function loadPipelineTags(): array
    {
        try {
            if ($this->appSettings->getStaleTagCleanupEnabled()) {
                $this->pipelineTags->cleanupStaleTags();
            }

            return $this->artifacts->tagIndex();
        } catch (\Exception $e) {
            return [];
        }
    }
}
