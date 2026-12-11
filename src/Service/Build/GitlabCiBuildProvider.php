<?php

namespace App\Service\Build;

use GuzzleHttp\Client;
use App\Service\Logger;
use App\Service\I18nService;
use App\Config\AppConfig;

class GitlabCiBuildProvider implements BuildProviderInterface
{
    private Client $http;
    private string $baseUrl;
    private ?Logger $logger;

    public function __construct(string $baseUrl, string $token, private I18nService $i18n, ?Logger $logger = null)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->logger  = $logger;
        $this->http    = new Client([
            'headers'         => ['PRIVATE-TOKEN' => $token],
            'timeout'         => 15,
            'connect_timeout' => 10,
            'http_errors'     => false,
        ]);
    }

    public function getName(): string
    {
        return AppConfig::PROVIDER_GITLAB_CI;
    }

    /** @return list<array<string, mixed>> */
    public function getPipelines(string $projectId, int $perPage = 20): array
    {
        $encoded = urlencode($projectId);
        $url = "{$this->baseUrl}/api/v4/projects/{$encoded}/pipelines?per_page={$perPage}&sort=desc";
        try {
            $resp = $this->http->get($url);
            $data = json_decode($resp->getBody(), true);
            if (!is_array($data)) {
                return [];
            }
            return array_values(array_map(fn($p) => [
                'id'         => $p['id'] ?? 0,
                'iid'        => $p['iid'] ?? 0,
                'status'     => BuildStatus::normalize((string) ($p['status'] ?? '')),
                'ref'        => $p['ref'] ?? '',
                'sha'        => $p['sha'] ?? '',
                'web_url'    => $p['web_url'] ?? '',
                'created_at' => $this->fmtTime($p['created_at'] ?? ''),
                'updated_at' => $this->fmtTime($p['updated_at'] ?? ''),
            ], $data));
        } catch (\Exception $e) {
            $this->logger?->error('GitLab CI pipeline query failed', ['project' => $projectId, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'GitLab CI');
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

    /** @return list<array<string, mixed>> */
    public function getJobs(string $projectId, int $pipelineId): array
    {
        $encoded = urlencode($projectId);
        $url = "{$this->baseUrl}/api/v4/projects/{$encoded}/pipelines/{$pipelineId}/jobs";
        try {
            $resp = $this->http->get($url);
            $data = json_decode($resp->getBody(), true);
            if (!is_array($data)) {
                return [];
            }
            return array_values(array_map(fn($j) => [
                'id'         => $j['id'] ?? 0,
                'name'       => $j['name'] ?? '',
                'stage'      => $j['stage'] ?? '',
                'status'     => BuildStatus::normalize((string) ($j['status'] ?? '')),
                'runner'     => $j['runner']['description'] ?? '',
                'created_at' => $j['created_at'] ?? '',
                'duration'   => $j['duration'] ?? 0,
            ], $data));
        } catch (\Exception $e) {
            $this->logger?->error('GitLab CI job query failed', ['project' => $projectId, 'pipeline' => $pipelineId, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'GitLab CI');
        }
    }

    public function getJobTrace(string $projectId, int $jobId): string
    {
        $encoded = urlencode($projectId);
        $url = "{$this->baseUrl}/api/v4/projects/{$encoded}/jobs/{$jobId}/trace";
        try {
            $resp = $this->http->get($url);
            $raw = (string) $resp->getBody();

            $raw = (string) preg_replace("/\e\[[0-9;]*[mK]/", '', $raw);
            $raw = (string) preg_replace('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d+Z\s+\d+[A-Z]\s+/m', '', $raw);
            return $raw;
        } catch (\Exception $e) {
            $this->logger?->error('GitLab CI job trace query failed', ['project' => $projectId, 'job' => $jobId, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'GitLab CI');
        }
    }

    /**
     * @param array<string, mixed> $variables
     * @return array<string, mixed>
     */
    public function trigger(string $projectId, string $ref, array $variables = []): array
    {
        $encoded = urlencode($projectId);
        $url = "{$this->baseUrl}/api/v4/projects/{$encoded}/pipeline?ref=" . urlencode($ref);
        try {
            $body = [];
            if ($variables) {
                $body['variables'] = array_map(fn($k, $v) => ['key' => $k, 'value' => $v], array_keys($variables), $variables);
            }
            $resp = $this->http->post($url, ['json' => $body]);
            $data = json_decode($resp->getBody(), true);
            return [
                'success' => $resp->getStatusCode() < 400,
                'pipeline_id' => $data['id'] ?? 0,
                'iid'         => $data['iid'] ?? 0,
                'web_url'     => $data['web_url'] ?? '',
                'message'     => $resp->getStatusCode() < 400 ? 'ok' : ($data['message'] ?? $this->i18n->trans('build.trigger_failed')),
            ];
        } catch (\Exception $e) {
            $this->logger?->error('GitLab CI trigger failed', ['project' => $projectId, 'ref' => $ref, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'GitLab CI');
        }
    }

    /** @return array<string, mixed> */
    public function retry(string $projectId, int $pipelineId): array
    {
        $encoded = urlencode($projectId);
        $url = "{$this->baseUrl}/api/v4/projects/{$encoded}/pipelines/{$pipelineId}/retry";
        try {
            $resp = $this->http->post($url);
            $data = json_decode($resp->getBody(), true);
            return [
                'success' => $resp->getStatusCode() < 400,
                'message' => $resp->getStatusCode() < 400 ? $this->i18n->trans('build.retry_triggered') : ($data['message'] ?? $this->i18n->trans('build.retry_failed')),
            ];
        } catch (\Exception $e) {
            $this->logger?->error('GitLab CI retry failed', ['project' => $projectId, 'pipeline' => $pipelineId, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'GitLab CI');
        }
    }

    /** @return array<string, mixed> */
    public function cancel(string $projectId, int $pipelineId): array
    {
        $encoded = urlencode($projectId);
        $url = "{$this->baseUrl}/api/v4/projects/{$encoded}/pipelines/{$pipelineId}/cancel";
        try {
            $resp = $this->http->post($url);
            $data = json_decode($resp->getBody(), true);
            return [
                'success' => $resp->getStatusCode() < 400,
                'message' => $resp->getStatusCode() < 400 ? $this->i18n->trans('build.cancel_triggered') : ($data['message'] ?? $this->i18n->trans('build.cancel_failed')),
            ];
        } catch (\Exception $e) {
            $this->logger?->error('GitLab CI cancel failed', ['project' => $projectId, 'pipeline' => $pipelineId, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'GitLab CI');
        }
    }

    /** @return list<array<string, mixed>> */
    public function getVariables(string $projectId): array
    {
        $encoded = urlencode($projectId);
        $url = "{$this->baseUrl}/api/v4/projects/{$encoded}/variables?per_page=100";
        try {
            $resp = $this->http->get($url);
            $data = json_decode($resp->getBody(), true);
            if (!is_array($data)) {
                return [];
            }
            return array_values(array_map(fn($v) => [
                'key'       => $v['key'] ?? '',
                'value'     => '***',    // 脱敏
                'protected' => $v['protected'] ?? false,
                'masked'    => $v['masked'] ?? false,
                'variable_type' => $v['variable_type'] ?? 'env_var',
            ], $data));
        } catch (\Exception $e) {
            $this->logger?->error('GitLab CI variables query failed', ['project' => $projectId, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'GitLab CI');
        }
    }

    /** @return array<int, string> */
    public function getBranches(string $projectId): array
    {
        $encoded = urlencode($projectId);
        $url = "{$this->baseUrl}/api/v4/projects/{$encoded}/repository/branches?per_page=100";
        try {
            $resp = $this->http->get($url);
            $data = json_decode($resp->getBody(), true);
            if (!is_array($data)) {
                return [];
            }
            return array_map(fn($b) => $b['name'] ?? '', $data);
        } catch (\Exception $e) {
            $this->logger?->warning('GitLab branch query failed', ['project' => $projectId, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'GitLab CI');
        }
    }

    /** @return list<array<string, mixed>> */
    public function getRunners(string $projectId): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public function setCommitStatus(string $projectId, string $sha, string $state, string $name, string $description, string $targetUrl = ''): array
    {
        $encoded = urlencode($projectId);
        $url = "{$this->baseUrl}/api/v4/projects/{$encoded}/statuses/{$sha}";
        try {
            $body = [
                'state'       => $state,
                'name'        => $name,
                'description' => $description,
            ];
            if ($targetUrl) {
                $body['target_url'] = $targetUrl;
            }

            $resp = $this->http->post($url, ['json' => $body]);
            $data = json_decode($resp->getBody(), true);
            return [
                'success' => $resp->getStatusCode() < 400,
                'message' => $resp->getStatusCode() < 400 ? $this->i18n->trans('git.status_written') : ($data['message'] ?? $this->i18n->trans('git.writeback_failed')),
            ];
        } catch (\Exception $e) {
            $this->logger?->error('GitLab commit status writeback failed', ['project' => $projectId, 'sha' => $sha, 'error' => $e->getMessage()]);
            BuildProviderError::throwFor($e, 'GitLab CI');
        }
    }
}
