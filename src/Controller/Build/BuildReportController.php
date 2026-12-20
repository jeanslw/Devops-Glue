<?php

declare(strict_types=1);

namespace App\Controller\Build;

use App\Config\AppConfig;
use App\Service\Build\BuildProviderRegistry;
use App\Service\Git\ProviderRegistry as GitProviderRegistry;
use App\Service\I18nService;
use App\Service\MappingManager;
use App\Service\OperationLogRepository;
use App\Service\PipelineArtifactService;
use App\Service\PipelineIdentity;
use App\Service\Registry\RegistryProviderInterface;
use App\Service\SecurityCheckRepository;
use App\Service\Settings;
use App\Service\TransactionManager;
use App\Service\WritebackQueueRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * 构建结果上报：commit status 安全扫描回写、custom_push 终态上报。
 */
final class BuildReportController extends BaseBuildController
{
    public function __construct(
        I18nService $i18n,
        Settings $config,
        MappingManager $mapping,
        OperationLogRepository $operationLog,
        private BuildProviderRegistry $registry,
        private GitProviderRegistry $gitRegistry,
        private ?RegistryProviderInterface $registryProvider,
        private PipelineArtifactService $artifacts,
        private SecurityCheckRepository $securityChecks,
        private TransactionManager $tx,
        private WritebackQueueRepository $writebackQueue
    ) {
        parent::__construct($i18n, $config, $mapping, $operationLog);
    }

    /**
     * 通用安全扫描回写端点：把扫描结果以 commit status 形式回写 Git 平台。
     *
     * @param array<string,string> $args
     */
    public function commitStatus(Request $request, Response $response, array $args): Response
    {
        $this->initAuthFromRequest($request);
        if ($resp = $this->requirePermission($response, AppConfig::PERM_CI_TRIGGER)) {
            return $resp;
        }

        $path = $args['path'] ?? '';
        $parsedBody = $request->getParsedBody();
        $body       = is_array($parsedBody) ? $parsedBody : [];


        $sha         = trim($body['sha'] ?? '');
        $state       = trim($body['state'] ?? '');
        $context     = trim($body['context'] ?? '');
        $description = trim($body['description'] ?? '');
        $targetUrl   = trim($body['target_url'] ?? '');
        $checkType   = trim($body['check_type'] ?? $context);
        $tag         = trim($body['tag'] ?? '');
        $pipelineId  = trim((string)($body['pipeline_iid'] ?? ''));

        if (empty($sha) || empty($state) || empty($context) || empty($description)) {
            return $this->jsonError($response, 'build.commit_status_missing_fields', 400);
        }

        // MySQL DDL 里 context 是 VARCHAR(255) NOT NULL：超长会在 strict mode 下让入队 500，
        // 非 strict 下静默截断并把两个不同 context 合并成同一个 Git 状态键。
        if (mb_strlen($context) > 255 || mb_strlen($checkType) > 255) {
            return $this->jsonError($response, 'build.commit_status_context_too_long', 400);
        }

        $validStates = ['pending', 'success', 'failed', 'error'];
        if (!in_array($state, $validStates, true)) {
            return $this->jsonError($response, 'build.commit_status_invalid_state', 400, [], ['states' => implode(', ', $validStates)]);
        }

        if (!preg_match('/^[0-9a-fA-F]{7,64}$/', $sha)) {
            return $this->jsonError($response, 'build.commit_status_invalid_sha', 400);
        }

        $row            = $this->mapping->resolveMapRow($path) ?? [];
        $gitPlatform    = (string) ($row['git_platform'] ?? '');
        $gitProjectId   = $row['project_id'] ?? null;
        $gitCurrentPath = (string) ($row['current_path'] ?? '');

        if (empty($gitPlatform)) {
            return $this->jsonError($response, 'build.commit_status_no_git_platform', 400, [], ['path' => $path]);
        }

        if (!$this->gitRegistry->isRegistered($gitPlatform)) {
            return $this->jsonError($response, 'build.git_platform_not_available', 400, [], ['platform' => $gitPlatform]);
        }

        // 异步回写：仅入队，不在此请求内调用 Git 平台。
        // Git Provider 的 HTTP 调用受调用方（CI 脚本）超时约束，历史上有 15s 超时失败且不可重投；
        // 入队后由 worker 消费，失败按退避重投，Git 平台按 (sha, context) 覆盖写故幂等。
        $gitRepo = $gitProjectId ? (string) $gitProjectId
            : (!empty($gitCurrentPath) ? $gitCurrentPath : $path);
        try {
            $jobId = $this->writebackQueue->enqueue([
                'git_platform' => $gitPlatform,
                'repo'         => $gitRepo,
                'sha'          => $sha,
                'state'        => $state,
                'context'      => $context,
                'description'  => $description,
                'target_url'   => $targetUrl,
                'project_path' => $path,
                'check_type'   => $checkType,
                'tag'          => $tag,
                'pipeline_id'  => $pipelineId,
                // commit-status 的 pipeline_id 是 Git 平台流水线号，不是构建 iid；
                // 该队列的 commit status 审计不参与构建 tag 投影，保留空 key 即可。
                'pipeline_key' => '',
            ]);
        } catch (\Throwable $e) {
            // DB 异常（表未迁移/连接耗尽）不能变成裸 500：CI 回调方会重试，且原本同步版本
            // 对 Git 侧失败是容错的。这里明确返回 503 让 CI 稍后重试入队。
            \App\Helper\Log::exception($e);
            return $this->jsonError($response, 'build.writeback_enqueue_failed', 503);
        }

        $payload = [
            'code'          => 202,
            'queued'        => true,
            'job_id'        => $jobId,
            'project'       => $path,
            'sha'           => $sha,
            'state'         => $state,
            'context'       => $context,
            'description'   => $description,
            'check_type'    => $checkType,
            'git_platform'  => $gitPlatform,
            // 兼容旧 CI 脚本：它们会读 commit_status.success 判断回写是否成功。
            // 异步后此处只表示「入队成功」，真正的 Git 回写结果稍后由 worker 完成。
            'commit_status' => [
                'success' => true,
                'message' => $this->__('build.writeback_queued'),
            ],
            'message'       => $this->__('build.writeback_queued'),
        ];
        // 保留旧版 ?format=xml 输出能力（旧版经 output() 支持），状态码同样为 202。
        if (($request->getQueryParams()['format'] ?? '') === 'xml') {
            return $this->xmlResponse($response, $payload, 202);
        }
        $response->getBody()->write((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $response->withStatus(202)->withHeader('Content-Type', 'application/json');
    }

    /**
     * 自定义推送式 CI（custom_push）一次性上报构建终态结果。
     *
     * @param array<string,string> $args
     */
    public function report(Request $request, Response $response, array $args): Response
    {
        $this->initAuthFromRequest($request);
        if ($resp = $this->requirePermission($response, AppConfig::PERM_CI_TRIGGER)) {
            return $resp;
        }

        $path        = $args['path'] ?? '';
        $parsedBody  = $request->getParsedBody();
        $body        = is_array($parsedBody) ? $parsedBody : [];
        $pipelineIid = (int) ($body['pipeline_iid'] ?? 0);
        $status      = trim((string) ($body['status'] ?? ''));
        $finishedAt  = trim((string) ($body['finished_at'] ?? ''));
        $tag         = trim((string) ($body['tag'] ?? ''));
        $sha         = trim((string) ($body['sha'] ?? ''));

        if ($pipelineIid <= 0) {
            return $this->jsonError($response, 'build.report_missing_pipeline_iid', 400);
        }
        if ($status === '') {
            return $this->jsonError($response, 'build.report_missing_status', 400);
        }
        if (!in_array($status, ['success', 'failed', 'aborted'], true)) {
            return $this->jsonError($response, 'build.report_invalid_status', 400);
        }
        if ($finishedAt === '') {
            return $this->jsonError($response, 'build.report_missing_finished_at', 400);
        }
        $normalizedFinished = $this->normalizeUtcTimestamp($finishedAt);
        if ($normalizedFinished === null) {
            return $this->jsonError($response, 'build.report_invalid_finished_at', 400);
        }
        $finishedAt = $normalizedFinished;
        // 规范化值写回 $body：让 provider 内部写入与 SQL 时序守卫看到同一格式/时区，
        // 避免库存 ISO、新来 epoch 时字符串比较结论相反而把合法较新上报静默丢弃（与全库 UTC 口径一致）。
        $body['finished_at'] = $finishedAt;

        $startedAt = trim((string) ($body['started_at'] ?? ''));
        if ($startedAt !== '') {
            $normalizedStarted = $this->normalizeUtcTimestamp($startedAt);
            if ($normalizedStarted === null) {
                return $this->jsonError($response, 'build.report_invalid_started_at', 400);
            }
            $body['started_at'] = $normalizedStarted;
        }
        if ($status === 'success' && $tag === '') {
            return $this->jsonError($response, 'build.report_success_requires_tag', 400);
        }

        [$provider, $projectId] = $this->resolve($path);
        if (!$this->registry->isRegistered($provider)) {
            return $this->jsonError($response, 'build.provider_not_configured', 400, [], ['provider' => $provider]);
        }

        $p = $this->registry->create($provider);
        if (!$p instanceof \App\Service\Build\CustomPushBuildProvider) {
            return $this->jsonError($response, 'build.report_only_custom_push', 400);
        }
        // 使用请求开始时的身份快照；映射在写库后被禁用时，审计不能再次解析并推翻已完成的上报。
        $identity = new PipelineIdentity($provider, $projectId, $pipelineIid);

        $registryRepo = '';
        $finalDigest = '';
        if ($status === 'success') {
            $row = $this->mapping->resolveMapRow($path);
            if ($row === null) {
                return $this->jsonError($response, 'build.report_success_missing_mapping', 400);
            }
            $registryRepo = trim((string) ($row['registry_repository'] ?? ''));
            if ($registryRepo === '') {
                return $this->jsonError($response, 'build.report_success_missing_registry_repo', 400);
            }
            if (!$this->isValidRegistryRepo($registryRepo)) {
                return $this->jsonError($response, 'build.report_invalid_registry_repo', 400);
            }
            if (($verifyErr = $this->verifyRegistryTag($registryRepo, $tag)) !== null) {
                return $this->jsonError($response, $verifyErr['key'], 400, [], $verifyErr['params']);
            }
            // 以仓库当前 digest 为准：未上报则解析，已上报则与仓库比对（不一致以仓库为准）
            $repoDigest = $this->resolveRegistryDigest($registryRepo, $tag);
            $bodyDigest = trim((string) ($body['digest'] ?? $body['image_digest'] ?? ''));
            $finalDigest = $repoDigest !== '' ? $repoDigest : $bodyDigest;
        }

        $txStarted = false;
        if ($status === 'success' && !$this->tx->inTransaction()) {
            $this->tx->begin();
            $txStarted = true;
        }
        try {
            $result = $p->report($projectId, $body);

            if (!empty($result['success']) && $status === 'success' && !in_array(($result['action'] ?? ''), ['ignored_stale', 'ignored_terminal'], true)) {
                if (
                    !$this->recordPipelineTag(
                        $projectId,
                        $identity,
                        $tag,
                        $registryRepo,
                        'success',
                        $finishedAt,
                        null,
                        $finalDigest
                    )
                ) {
                    if ($txStarted) {
                        $this->tx->rollBack();
                    }
                    $this->recordReportAudit($path, $sha, $status, $tag, ['success' => false, 'message' => $this->__('build.report_artifact_db_write_failed')], $identity);
                    return $this->jsonError($response, 'build.report_artifact_write_failed', 500);
                }
            }

            if ($txStarted) {
                $this->tx->commit();
            }
        } catch (\Throwable $e) {
            if ($txStarted) {
                $this->tx->rollBack();
            }
            \App\Helper\Log::exception($e);
            $this->recordReportAudit($path, $sha, $status, $tag, ['success' => false, 'message' => $e->getMessage()], $identity);
            return $this->jsonError($response, 'build.report_write_failed', 500);
        }

        $this->recordReportAudit($path, $sha, $status, $tag, $result, $identity);

        return $this->output($response, [
            'build_provider' => $provider,
            'pipeline_iid'   => $pipelineIid,
        ] + $result, $request);
    }

    private function isValidRegistryRepo(string $repo): bool
    {
        return (bool) preg_match('#^[A-Za-z0-9][A-Za-z0-9._-]*(/[A-Za-z0-9][A-Za-z0-9._-]*)+$#', $repo);
    }

    /**
     * 校验镜像仓库与 tag 真实存在：null 表示命中，否则返回结构化错误（分两步：先仓库后 tag）。
     * @return array{key:string,params:array<string,string>}|null
     */
    private function verifyRegistryTag(string $repo, string $tag): ?array
    {
        if (!$this->registryProvider) {
            return ['key' => 'build.registry_unconfigured_verify', 'params' => []];
        }
        if (!$this->isValidRegistryRepo($repo)) {
            return ['key' => 'build.registry_repo_format_verify', 'params' => []];
        }

        try {
            if (!$this->registryProvider->repositoryExists($repo)) {
                return ['key' => 'build.registry_repo_not_exist', 'params' => ['repo' => $repo]];
            }
            $tags = $this->registryProvider->getTags($repo);
        } catch (\Throwable $e) {
            return ['key' => 'build.registry_unreachable_verify', 'params' => ['error' => $e->getMessage()]];
        }

        if (isset($tags['error'])) {
            return ['key' => 'build.registry_tag_query_failed', 'params' => ['error' => $this->registryErrorMessage($tags), 'repo' => $repo]];
        }
        if (!in_array($tag, $tags, true)) {
            return ['key' => 'build.registry_tag_not_found', 'params' => ['repo' => $repo, 'tag' => $tag]];
        }
        return null;
    }

    /**
     * 从镜像仓库解析指定 tag 当前的 digest（以仓库为准）。失败或不可达返回空串。
     */
    private function resolveRegistryDigest(string $repo, string $tag): string
    {
        if (!$this->registryProvider || $tag === '') {
            return '';
        }
        try {
            $details = $this->registryProvider->getTagDetails($repo);
            if (isset($details['error'])) {
                return '';
            }
            foreach ($details as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $name = (string) ($row['name'] ?? $row['tag'] ?? '');
                if ($name !== $tag) {
                    continue;
                }
                $d = trim((string) ($row['digest'] ?? ''));
                if ($d !== '') {
                    return $d;
                }
            }
        } catch (\Throwable $e) {
            \App\Helper\Log::exception($e);
        }
        return '';
    }

    /**
     * 把仓库提供方错误数组翻译成对用户明确的错误描述（据 http_code 区分不可达/认证失败/资源不存在）。
     *
     * @param array{http_code?: int, error?: string} $err
     */
    private function registryErrorMessage(array $err): string
    {
        $httpCode = $err['http_code'] ?? 0;
        $msg      = $err['error'] ?? $this->__('build.unknown_error');
        if ($httpCode === 0) {
            // http_code 为 0 表示请求层未拿到响应（不可达/超时）；provider 的 not-found 已带 404 由上方分支处理
            return $this->__('build.registry_unreachable_msg', ['msg' => $msg]);
        }
        if ($httpCode === 404) {
            return $this->__('build.registry_not_found_404');
        }
        if ($httpCode === 401 || $httpCode === 403) {
            return $this->__('build.registry_auth_failed_http', ['code' => (string) $httpCode]);
        }
        if ($httpCode >= 500) {
            return $this->__('build.registry_server_error', ['code' => (string) $httpCode]);
        }
        return $this->__('build.registry_http_error_msg', ['code' => (string) $httpCode, 'msg' => $msg]);
    }

    private function recordPipelineTag(
        string $projectKey,
        PipelineIdentity $identity,
        string $tag,
        string $registryRepo = '',
        string $status = '',
        ?string $sourceUpdatedAt = null,
        ?string $createdAt = null,
        ?string $digest = null
    ): bool {
        if (empty($projectKey) || $identity->pipelineIid <= 0 || empty($tag) || empty($registryRepo)) {
            return false;
        }
        if (mb_strlen($tag) > 255 || mb_strlen($projectKey) > 255 || mb_strlen($identity->projectId) > 255) {
            return false;
        }

        try {
            $artifact = $this->artifacts->record(
                $identity,
                $projectKey,
                $tag,
                $registryRepo,
                $status,
                $sourceUpdatedAt,
                $createdAt,
                $digest
            );
            if (!$artifact['written'] && !$artifact['ignored']) {
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            \App\Helper\Log::exception($e);
            return false;
        }
    }

    /**
     * 把 custom_push 构建终态（成功 / 失败 / 中止）写入 ci_security_checks 审计表，
     * 与 commitStatus / registry-sync 等端点保持一致的审计覆盖。
     *
     * @param array<string,mixed> $result
     */
    private function recordReportAudit(string $path, string $sha, string $status, string $tag, array $result, PipelineIdentity $identity): void
    {
        $description = 'custom_push build final status: ' . $status . ($tag !== '' ? ' → ' . $tag : '');
        // 审计 state 归一到 failed：审计页 state 过滤只有 success/failed/pending/error，
        // 中止（aborted）视作非成功归入 failed；原始中止语义保留在 description，且与 writeback_status 的失败口径一致。
        $auditState = $status === 'aborted' ? 'failed' : $status;
        $this->securityChecks->record(
            $path,
            $sha,
            $auditState,
            'custom_push',
            $description,
            'custom_push',
            $tag,
            !empty($result['success']) ? 'success' : 'failed',
            (string) ($result['message'] ?? ''),
            (string) $identity->pipelineIid,
            $identity->storageKey()
        );
    }

    /**
     * 将 ISO 8601 / 日期时间 / 秒或毫秒时间戳归一为 UTC 的 Y-m-d H:i:s。
     * 非法或越界返回 null。
     */
    private function normalizeUtcTimestamp(string $value): ?string
    {
        $isIso = preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/', $value) === 1;
        $isEpoch = ctype_digit($value);
        if (!$isIso && !$isEpoch) {
            return null;
        }
        if ($isEpoch) {
            $ts = (int) $value;
            if (strlen($value) > 11) {
                $ts = intdiv($ts, 1000);
            }
            if ($ts < 946684800 || $ts > 32503680000) {
                return null;
            }
            return gmdate('Y-m-d H:i:s', $ts);
        }
        $ts = @strtotime($value);
        if ($ts === false) {
            return null;
        }
        return gmdate('Y-m-d H:i:s', $ts);
    }
}
