<?php

namespace App\Service\Build;

use GuzzleHttp\Client;
use App\Service\Logger;
use App\Service\I18nService;
use App\Config\AppConfig;

/**
 * Gitea Actions 构建 Provider（拉取式 CI）。
 *
 * 对接 Gitea Actions API（Gitea 1.21+ 逐步开放）。Gitea Actions 的流水线 API
 * 较 GitLab 更晚进入稳定 `/api/v1`，不同版本端点可用性不一，因此每个方法都
 * 独立 try/catch，接口不可用或老版本时返回空结果或说明文案，不抛错中断。
 *
 * projectId 约定为 `owner/repo`（与 job_git_map.job_name/current_path 一致）。
 */
class GiteaCiBuildProvider implements BuildProviderInterface
{
    private Client $http;
    private string $baseUrl;
    private ?Logger $logger;

    public function __construct(string $baseUrl, string $token, private I18nService $i18n, ?Logger $logger = null)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->logger  = $logger;
        $this->http    = new Client([
            'headers'         => ['Authorization' => 'token ' . $token],
            'timeout'         => 15,
            'connect_timeout' => 10,
            'http_errors'     => false,
        ]);
    }

    public function getName(): string
    {
        return AppConfig::PROVIDER_GITEA_CI;
    }

    /**
     * 拆分 projectId（owner/repo）为 [owner, repo]，非法则返回 null
     * @return ?list<string>
     */
    private function splitRepo(string $projectId): ?array
    {
        $parts = explode('/', $projectId, 2);
        $owner = trim($parts[0]);
        $repo  = trim($parts[1] ?? '');
        if ($owner === '' || $repo === '') {
            return null;
        }
        return [$owner, $repo];
    }

    /** @return list<array<string, mixed>> */
    public function getPipelines(string $projectId, int $perPage = 20): array
    {
        $repo = $this->splitRepo($projectId);
        if (!$repo) {
            return [];
        }
        [$owner, $repoName] = $repo;
        $url = "{$this->baseUrl}/api/v1/repos/{$owner}/{$repoName}/actions/runs?limit={$perPage}&page=1";
        try {
            $resp = $this->http->get($url);

            if ($resp->getStatusCode() >= 400) {
                $this->logger?->debug('Gitea Actions runs endpoint unavailable', ['project' => $projectId, 'status' => $resp->getStatusCode()]);
                return [];
            }
            $data = json_decode($resp->getBody(), true);
            if (!is_array($data)) {
                return [];
            }


            $runs = $data['workflow_runs'] ?? $data;
            if (!is_array($runs)) {
                return [];
            }
            return array_values(array_map(fn($r) => [
                'id'         => $r['id'] ?? 0,
                'iid'        => $r['run_number'] ?? 0,
                'status'     => BuildStatus::normalize((string) ($r['status'] ?? '')),
                'ref'        => $r['head_branch'] ?? '',
                'sha'        => $r['head_sha'] ?? '',
                'web_url'    => "{$this->baseUrl}/{$owner}/{$repoName}/actions/runs/" . ($r['id'] ?? 0),
                // Gitea 1.27 的 run 对象无 created_at/updated_at，只有 started_at/completed_at（与 jobs 一致）
                'created_at' => $this->fmtTime($r['started_at'] ?? ''),
                'updated_at' => $this->fmtTime($r['completed_at'] ?? ''),
            ], $runs));
        } catch (\Exception $e) {
            $this->logger?->error('Gitea Actions runs query failed', ['project' => $projectId, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'Gitea CI');
        }
    }

    private function fmtTime(string $iso): string
    {
        if (empty($iso)) {
            return '';
        }
        $ts = strtotime($iso);
        return $ts ? gmdate('Y-m-d H:i:s', $ts) : $iso;
    }

    /** job 耗时（秒）：stopped_at - started_at，任一缺失或非法返回 0 */
    private function calcDuration(string $startedAt, string $stoppedAt): int
    {
        $start = strtotime($startedAt);
        $stop  = strtotime($stoppedAt);
        if ($start !== false && $stop !== false && $stop >= $start) {
            return $stop - $start;
        }
        return 0;
    }

    /** @return list<array<string, mixed>> */
    public function getJobs(string $projectId, int $pipelineId): array
    {
        $repo = $this->splitRepo($projectId);
        if (!$repo) {
            return [];
        }
        [$owner, $repoName] = $repo;
        $url = "{$this->baseUrl}/api/v1/repos/{$owner}/{$repoName}/actions/runs/{$pipelineId}/jobs";
        try {
            $resp = $this->http->get($url);
            if ($resp->getStatusCode() >= 400) {
                return [];
            }
            $data = json_decode($resp->getBody(), true);
            if (!is_array($data)) {
                return [];
            }


            $jobs = $data['jobs'] ?? $data;
            if (!is_array($jobs)) {
                return [];
            }
            return array_values(array_map(fn($j) => [
                'id'         => $j['id'] ?? 0,
                'name'       => $j['name'] ?? ($j['display_title'] ?? ''),
                'stage'      => '',
                'status'     => BuildStatus::normalize((string) ($j['status'] ?? '')),
                'runner'     => $j['runner_name'] ?? '',
                'runner_id'  => $j['runner_id'] ?? null,
                'created_at' => $j['started_at'] ?? '',
                'duration'   => $this->calcDuration((string) ($j['started_at'] ?? ''), (string) ($j['completed_at'] ?? '')),
            ], $jobs));
        } catch (\Exception $e) {
            $this->logger?->error('Gitea Actions jobs query failed', ['project' => $projectId, 'pipeline' => $pipelineId, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'Gitea CI');
        }
    }

    public function getJobTrace(string $projectId, int $jobId): string
    {
        $repo = $this->splitRepo($projectId);
        if (!$repo) {
            return $this->i18n->trans('build.log_unavailable');
        }
        [$owner, $repoName] = $repo;
        $url = "{$this->baseUrl}/api/v1/repos/{$owner}/{$repoName}/actions/jobs/{$jobId}/logs";
        try {
            $resp = $this->http->get($url);
            if ($resp->getStatusCode() >= 400) {
                return $this->i18n->trans('build.log_unavailable_http', ['code' => $resp->getStatusCode()]);
            }
            $raw = (string) $resp->getBody();
            return (string) preg_replace("/\e\[[0-9;]*[mK]/", '', $raw);
        } catch (\Exception $e) {
            $this->logger?->error('Gitea Actions log query failed', ['project' => $projectId, 'job' => $jobId, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'Gitea CI');
        }
    }

    /**
     * @param array<string, mixed> $variables
     * @return array<string, mixed>
     */
    public function trigger(string $projectId, string $ref, array $variables = []): array
    {
        $repo = $this->splitRepo($projectId);
        if (!$repo) {
            return ['success' => false, 'message' => $this->i18n->trans('git.repo_path_invalid')];
        }
        [$owner, $repoName] = $repo;

        $workflow = trim((string) ($variables['workflow'] ?? ''));
        unset($variables['workflow']);
        if ($workflow === '') {
            $workflows = $this->getWorkflows($projectId);
            return [
                'success'   => false,
                'message'   => $this->i18n->trans('build.workflow_required', ['name' => 'Gitea Actions']),
                'workflows' => $workflows,
            ];
        }
        $url = "{$this->baseUrl}/api/v1/repos/{$owner}/{$repoName}/actions/workflows/" . rawurlencode($workflow) . '/dispatches?return_run_details=true';
        try {
            $ref = trim($ref) ?: 'main';
            if (!str_starts_with($ref, 'refs/')) {
                $ref = 'refs/heads/' . $ref;
            }
            $body = ['ref' => $ref];
            if ($variables) {
                $body['inputs'] = $variables;
            }
            $resp = $this->http->post($url, ['json' => $body]);
            $data = json_decode($resp->getBody(), true);
            $ok = $resp->getStatusCode() < 400;


            return [
                'success' => $ok,
                'run_id'  => $ok ? ($data['workflow_run_id'] ?? $data['id'] ?? null) : null,
                'web_url' => $ok ? ($data['html_url'] ?? $data['run_url'] ?? '') : '',
                'message' => $ok ? $this->i18n->trans('build.workflow_triggered') : ($data['message'] ?? $this->i18n->trans('build.trigger_failed')),
            ];
        } catch (\Exception $e) {
            $this->logger?->error('Gitea Actions trigger failed', ['project' => $projectId, 'ref' => $ref, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'Gitea CI');
        }
    }

    /** @return array<string, mixed> */
    public function retry(string $projectId, int $pipelineId): array
    {
        $repo = $this->splitRepo($projectId);
        if (!$repo) {
            return ['success' => false, 'message' => $this->i18n->trans('git.repo_path_invalid')];
        }
        [$owner, $repoName] = $repo;
        $url = "{$this->baseUrl}/api/v1/repos/{$owner}/{$repoName}/actions/runs/{$pipelineId}/rerun";
        try {
            $resp = $this->http->post($url);
            $data = json_decode($resp->getBody(), true);
            return [
                'success' => $resp->getStatusCode() < 400,
                'message' => $resp->getStatusCode() < 400 ? $this->i18n->trans('build.rerun_triggered') : ($data['message'] ?? $this->i18n->trans('build.rerun_failed')),
            ];
        } catch (\Exception $e) {
            $this->logger?->error('Gitea Actions rerun failed', ['project' => $projectId, 'run' => $pipelineId, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'Gitea CI');
        }
    }

    /** @return array<string, mixed> */
    public function cancel(string $projectId, int $pipelineId): array
    {
        $repo = $this->splitRepo($projectId);
        if (!$repo) {
            return ['success' => false, 'message' => $this->i18n->trans('git.repo_path_invalid')];
        }
        [$owner, $repoName] = $repo;
        $url = "{$this->baseUrl}/api/v1/repos/{$owner}/{$repoName}/actions/runs/{$pipelineId}/cancel";
        try {
            $resp = $this->http->post($url);
            $status = $resp->getStatusCode();
            $data = json_decode($resp->getBody(), true);


            if ($status === 404 || $status === 405) {
                return ['success' => false, 'message' => $this->i18n->trans('build.gitea_no_cancel_api')];
            }
            return [
                'success' => $status < 400,
                'message' => $status < 400 ? $this->i18n->trans('build.cancel_triggered') : ($data['message'] ?? $this->i18n->trans('build.cancel_failed')),
            ];
        } catch (\Exception $e) {
            $this->logger?->error('Gitea Actions cancel failed', ['project' => $projectId, 'run' => $pipelineId, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'Gitea CI');
        }
    }

    /** @return list<array<string, mixed>> */
    public function getVariables(string $projectId): array
    {
        $repo = $this->splitRepo($projectId);
        if (!$repo) {
            return [];
        }
        [$owner, $repoName] = $repo;
        $url = "{$this->baseUrl}/api/v1/repos/{$owner}/{$repoName}/actions/variables?limit=100&page=1";
        try {
            $resp = $this->http->get($url);
            if ($resp->getStatusCode() >= 400) {
                return [];
            }
            $data = json_decode($resp->getBody(), true);
            if (!is_array($data)) {
                return [];
            }
            $vars = [];
            foreach ($data as $v) {
                $name = (string) ($v['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $vars[] = [
                    'key'   => $name,
                    'value' => '***',
                    'type'  => 'string',
                ];
            }
            return $vars;
        } catch (\Exception $e) {
            $this->logger?->error('Gitea Actions variables query failed', ['project' => $projectId, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'Gitea CI');
        }
    }

    /**
     * 仓库可用 workflow 列表（id=文件名 dispatch 用；name=展示名；path=文件路径；state=active/disabled）
     * @return list<array<string, mixed>>
     */
    public function getWorkflows(string $projectId): array
    {
        $repo = $this->splitRepo($projectId);
        if (!$repo) {
            return [];
        }
        [$owner, $repoName] = $repo;
        $url = "{$this->baseUrl}/api/v1/repos/{$owner}/{$repoName}/actions/workflows";
        try {
            $resp = $this->http->get($url);
            if ($resp->getStatusCode() >= 400) {
                return [];
            }
            $data = json_decode($resp->getBody(), true);
            if (!is_array($data)) {
                return [];
            }
            return array_values(array_map(fn($w) => [
                'id'    => $w['id'] ?? '',
                'name'  => $w['name'] ?? '',
                'path'  => $w['path'] ?? '',
                'state' => $w['state'] ?? '',
            ], $data['workflows'] ?? []));
        } catch (\Exception $e) {
            $this->logger?->error('Gitea Actions workflows query failed', ['project' => $projectId, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'Gitea CI');
        }
    }

    /**
     * repo 级 runner 状态（Gitea 1.21+）：online/offline + busy + labels；last_seen 不暴露。
     * 注意：Gitea 1.27 的 ActionRunner 仅含 id/name/status/busy/disabled/ephemeral/labels，
     * os/arch/version 字段 1.27 不返回，保留在此仅为占位（恒为空串），勿依赖。
     * @return list<array<string, mixed>>
     */
    public function getRunners(string $projectId): array
    {
        $repo = $this->splitRepo($projectId);
        if (!$repo) {
            return [];
        }
        [$owner, $repoName] = $repo;
        $url = "{$this->baseUrl}/api/v1/repos/{$owner}/{$repoName}/actions/runners?page=1&limit=100";
        try {
            $resp = $this->http->get($url);
            if ($resp->getStatusCode() >= 400) {
                return [];
            }
            $data = json_decode($resp->getBody(), true);
            if (!is_array($data)) {
                return [];
            }
            return array_values(array_map(fn($r) => [
                'id'       => $r['id'] ?? 0,
                'name'     => $r['name'] ?? '',
                'status'   => $r['status'] ?? 'unknown',
                'busy'     => (bool) ($r['busy'] ?? false),
                'labels'   => array_column((array) ($r['labels'] ?? []), 'name'),
                'os'       => $r['os'] ?? '',
                'arch'     => $r['arch'] ?? '',
                'version'  => $r['version'] ?? '',
                'disabled' => (bool) ($r['disabled'] ?? false),
            ], $data['runners'] ?? []));
        } catch (\Exception $e) {
            $this->logger?->error('Gitea Actions runners query failed', ['project' => $projectId, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'Gitea CI');
        }
    }

    /** @return array<int, string> */
    public function getBranches(string $projectId): array
    {
        $repo = $this->splitRepo($projectId);
        if (!$repo) {
            return [];
        }
        [$owner, $repoName] = $repo;
        $url = "{$this->baseUrl}/api/v1/repos/{$owner}/{$repoName}/branches?limit=100&page=1";
        try {
            $resp = $this->http->get($url);
            if ($resp->getStatusCode() >= 400) {
                return [];
            }
            $data = json_decode($resp->getBody(), true);
            if (!is_array($data)) {
                return [];
            }
            return array_values(array_filter(array_map(fn($b) => $b['name'] ?? '', $data), fn($n) => $n !== ''));
        } catch (\Exception $e) {
            $this->logger?->warning('Gitea branch query failed', ['project' => $projectId, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'Gitea CI');
        }
    }

    /** @return array<string, mixed> */
    public function setCommitStatus(string $projectId, string $sha, string $state, string $name, string $description, string $targetUrl = ''): array
    {
        $repo = $this->splitRepo($projectId);
        if (!$repo) {
            return ['success' => false, 'message' => $this->i18n->trans('git.repo_path_invalid')];
        }
        [$owner, $repoName] = $repo;
        $body = [
            'state'       => $state,
            'context'     => $name,
            'description' => $description,
        ];
        if ($targetUrl) {
            $body['target_url'] = $targetUrl;
        }
        $url = "{$this->baseUrl}/api/v1/repos/{$owner}/{$repoName}/statuses/{$sha}";
        try {
            $resp = $this->http->post($url, ['json' => $body]);
            $data = json_decode($resp->getBody(), true);
            return [
                'success' => $resp->getStatusCode() < 400,
                'message' => $resp->getStatusCode() < 400 ? $this->i18n->trans('git.status_written') : ($data['message'] ?? $this->i18n->trans('git.writeback_failed')),
            ];
        } catch (\Exception $e) {
            $this->logger?->error('Gitea commit status writeback failed', ['project' => $projectId, 'sha' => $sha, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'Gitea CI');
        }
    }
}
