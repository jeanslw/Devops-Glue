<?php

namespace App\Service;

use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Client;

class JenkinsService
{
    private Client $client;
    private string $baseUrl;
    private ?Logger $logger = null;
    private ?string $cachedVersion = null;

    /**
     * @param array<string,string> $config
     */
    public function __construct(array $config, ?Logger $logger = null)
    {
        $this->baseUrl = rtrim($config['url'], '/');
        $this->client = new Client([
            'auth'    => [$config['user'], $config['token']],
            'headers' => ['Content-Type' => 'application/json'],
            'cookies' => true,
            'timeout' => 30, 'connect_timeout' => 10,
        ]);
        $this->logger = $logger;
    }

    /**
     * 获取 Jenkins 版本号（惰性缓存）
     */
    public function getVersion(): ?string
    {
        if ($this->cachedVersion !== null) {
            return $this->cachedVersion;
        }
        try {
            $resp = $this->client->get("{$this->baseUrl}/api/json");
            $data = json_decode($resp->getBody(), true);
            $header = $resp->getHeaderLine('X-Jenkins');
            $this->cachedVersion = $data['version'] ?? ($header ?: null);
        } catch (\Exception $e) {
            $this->logger?->debug('Jenkins version fetch failed', ['error' => $e->getMessage()]);
            $this->cachedVersion = '';
        }
        return $this->cachedVersion ?: null;
    }

    /** @return list<string> */
    public function getAllJobs(): array
    {
        $url = "{$this->baseUrl}/api/json?tree=jobs[name,jobs[name,jobs[name]]]";
        $resp = $this->client->get($url);
        $data = json_decode($resp->getBody(), true);
        return $this->flattenJobs($data['jobs'] ?? []);
    }

    /**
     * @param list<array<string,mixed>> $jobs
     * @return list<string>
     */
    private function flattenJobs(array $jobs, string $prefix = ''): array
    {
        $result = [];
        foreach ($jobs as $job) {
            $name = trim((string) ($job['name'] ?? ''));
            $fullName = $prefix ? "{$prefix}/{$name}" : $name;
            if (isset($job['jobs']) && is_array($job['jobs'])) {
                $result = array_merge($result, $this->flattenJobs(array_values($job['jobs']), $fullName));
            } else {
                $result[] = $fullName;
            }
        }
        return $result;
    }

    /** @return array{type: string, fullName: string}|null */
    public function resolvePath(string $path): ?array
    {
        $jobUrl = $this->getJobUrl($path);
        try {
            $resp = $this->client->get("{$jobUrl}/api/json");
            $info = json_decode($resp->getBody(), true);
            $class = $info['_class'] ?? '';
            if (preg_match('/(WorkflowJob|WorkflowMultiBranchProject|FreeStyleProject)/', $class)) {
                return ['type' => 'job', 'fullName' => $path];
            }
            if (str_contains($class, 'Folder')) {
                return ['type' => 'folder', 'fullName' => $path];
            }
        } catch (ConnectException | ServerException $e) {
            throw new \App\Exceptions\ApiException('Jenkins service unreachable (connection failed or 5xx)', 502, null, 'jenkins.unreachable');
        } catch (\Exception $e) {
            $this->logger?->debug('Jenkins resolvePath: direct path resolution failed', [
                'path'  => $path,
                'error' => $e->getMessage(),
            ]);
        }

        $parts = explode('/', $path);
        if (count($parts) >= 2) {
            $job = array_pop($parts);
            $folder = implode('/', $parts);
            $folderUrl = $this->getJobUrl($folder);
            try {
                $resp = $this->client->get("{$folderUrl}/api/json?tree=jobs[name,_class]");
                $data = json_decode($resp->getBody(), true);
                foreach ($data['jobs'] ?? [] as $item) {
                    if ($item['name'] === $job && preg_match('/(WorkflowJob|WorkflowMultiBranchProject|FreeStyleProject)/', $item['_class'])) {
                        return ['type' => 'job', 'fullName' => "{$folder}/{$job}"];
                    }
                }
            } catch (ConnectException | ServerException $e) {
                throw new \App\Exceptions\ApiException('Jenkins service unreachable (connection failed or 5xx)', 502, null, 'jenkins.unreachable');
            } catch (\Exception $e) {
                $this->logger?->debug('Jenkins resolvePath: lookup inside folder failed', [
                    'folder' => $folder,
                    'job'    => $job,
                    'error'  => $e->getMessage(),
                ]);
            }
        }
        return null;
    }

    /** @return list<string> */
    public function getGitRemotes(string $jobPath): array
    {
        $jobUrl = $this->getJobUrl($jobPath);
        $resp = $this->client->get("{$jobUrl}/api/json?tree=scm[sources[remote],userRemoteConfigs[url]],definition[scm[sources[remote],userRemoteConfigs[url]]]");
        $data = json_decode($resp->getBody(), true);
        $remotes = [];
        if (isset($data['scm']['sources'])) {
            foreach ($data['scm']['sources'] as $src) {
                if (!empty($src['remote'])) {
                    $remotes[] = $src['remote'];
                }
            }
        }
        if (isset($data['scm']['userRemoteConfigs'])) {
            foreach ($data['scm']['userRemoteConfigs'] as $cfg) {
                if (!empty($cfg['url'])) {
                    $remotes[] = $cfg['url'];
                }
            }
        }
        if (isset($data['definition']['scm']['sources'])) {
            foreach ($data['definition']['scm']['sources'] as $src) {
                if (!empty($src['remote'])) {
                    $remotes[] = $src['remote'];
                }
            }
        }
        if (isset($data['definition']['scm']['userRemoteConfigs'])) {
            foreach ($data['definition']['scm']['userRemoteConfigs'] as $cfg) {
                if (!empty($cfg['url'])) {
                    $remotes[] = $cfg['url'];
                }
            }
        }
        return $remotes;
    }

    /**
     * @return list<string>|array<string, array{
     *     choices: list<mixed>,
     *     _class: string,
     *     defaultValue: mixed,
     *     description: string
     * }>
     */
    public function getParameters(string $jobPath, ?int $buildId = null): array
    {
        if ($buildId === null) {
            return $this->getCurrentParameters($jobPath);
        }
        if ($buildId === 0) {
            return $this->getLatestBuildParametersList($jobPath);
        }
        return $this->getBuildParameters($jobPath, $buildId);
    }

    /**
     * 获取 Job 参数定义，返回 name => [choices, _class, defaultValue, description] 映射
     * @return array<string, array{choices: list<mixed>, _class: string, defaultValue: mixed, description: string}>
     */
    public function getParameterDefinitions(string $jobPath): array
    {
        $jobUrl = $this->getJobUrl($jobPath);
        $resp = $this->client->get("{$jobUrl}/api/json?tree=property[parameterDefinitions[name,choices,choiceListMetadata,value,defaultValue,description,_class]]");
        $data = json_decode($resp->getBody(), true);
        $params = [];
        foreach ($data['property'] ?? [] as $prop) {
            foreach ($prop['parameterDefinitions'] ?? [] as $def) {
                $name = $def['name'] ?? '';
                $class = $def['_class'] ?? '';
                $choices = [];
                if (isset($def['choices']) && is_array($def['choices'])) {
                    $choices = $def['choices'];
                } elseif (isset($def['choiceListMetadata']) && is_array($def['choiceListMetadata'])) {
                    $choices = array_column($def['choiceListMetadata'], 'value');
                } elseif (isset($def['value']) && is_string($def['value'])) {
                    $choices = array_filter(array_map('trim', explode("\n", $def['value'])));
                } elseif (isset($def['defaultValue'])) {
                    $choices = [$def['defaultValue']];
                }
                if (!empty($name)) {
                    $params[$name] = [
                        'choices' => array_values($choices),
                        '_class' => $class,
                        'defaultValue' => $def['defaultValue'] ?? null,
                        'description' => $def['description'] ?? '',
                    ];
                }
            }
        }
        return $params;
    }

    /**
     * @return array<string, array{
     *     choices: list<mixed>,
     *     _class: string,
     *     defaultValue: mixed,
     *     description: string
     * }>
     */
    private function getCurrentParameters(string $jobPath): array
    {
        return $this->getParameterDefinitions($jobPath);
    }

    /** @return list<string> */
    private function getLatestBuildParametersList(string $jobPath): array
    {
        $lastBuild = $this->getLastBuild($jobPath);
        if (!$lastBuild) {
            return [];
        }
        $resp = $this->client->get("{$lastBuild['url']}/api/json?tree=actions[parameters[name]]");
        $data = json_decode($resp->getBody(), true);
        $names = [];
        foreach ($data['actions'] ?? [] as $action) {
            foreach ($action['parameters'] ?? [] as $p) {
                $names[] = $p['name'];
            }
        }
        return array_values(array_unique($names));
    }

    /** @return list<string> */
    private function getBuildParameters(string $jobPath, int $buildId): array
    {
        $buildUrl = $this->getBuildUrl($jobPath, $buildId);
        $resp = $this->client->get("{$buildUrl}/api/json?tree=actions[parameters[name]]");
        $data = json_decode($resp->getBody(), true);
        $names = [];
        foreach ($data['actions'] ?? [] as $action) {
            foreach ($action['parameters'] ?? [] as $p) {
                $names[] = $p['name'];
            }
        }
        return array_values(array_unique($names));
    }

    /**
     * @param array<string,string> $parameters
     * @return array{queue_id: string|null, queue_url: string, message?: string}
     */
    public function triggerBuild(string $jobPath, array $parameters): array
    {
        $jobUrl = $this->getJobUrl($jobPath);
        $buildUrl = "{$jobUrl}/buildWithParameters";

        try {
            $response = $this->client->post($buildUrl, ['query' => $parameters]);
        } catch (ClientException $e) {
            if ($e->getResponse()->getStatusCode() === 403) {
                $crumb = $this->getCrumb();
                if ($crumb) {
                    try {
                        $response = $this->client->post($buildUrl, [
                            'query'   => $parameters,
                            'headers' => [$crumb['field'] => $crumb['value']]
                        ]);
                    } catch (ClientException $e2) {
                        $body = $e2->getResponse()->getBody()->getContents();
                        $this->logger?->error('Build trigger failed (still 403 after CSRF retry)', [
                            'job'    => $jobPath,
                            'params' => array_keys($parameters),
                            'body'   => $body,
                        ]);
                        throw new \RuntimeException(
                            "Trigger build failed (insufficient permissions or invalid Job configuration) HTTP 403, Jenkins response: " . $body
                        );
                    }
                } else {
                    $body = $e->getResponse()->getBody()->getContents();
                    $this->logger?->error('Build trigger failed (cannot obtain CSRF crumb)', [
                        'job'  => $jobPath,
                        'body' => $body,
                    ]);
                    throw new \RuntimeException(
                        "Trigger build failed (insufficient permissions) HTTP 403, and unable to obtain a CSRF crumb, Jenkins response: " . $body
                    );
                }
            } else {
                throw $e;
            }
        }

        $location = $response->getHeaderLine('Location');
        preg_match('#/(\d+)/?$#', $location, $matches);
        $queueId = $matches[1] ?? null;
        return [
            'queue_id'  => $queueId,
            'queue_url' => $location ?: ($this->baseUrl . '/queue/item/' . $queueId),
        ];
    }

    /** @return array{field: string, value: string}|null */
    private function getCrumb(): ?array
    {
        try {
            $resp = $this->client->get("{$this->baseUrl}/crumbIssuer/api/json");
            $data = json_decode($resp->getBody(), true);
            return [
                'field' => $data['crumbRequestField'] ?? 'Jenkins-Crumb',
                'value' => $data['crumb'] ?? ''
            ];
        } catch (\Exception $e) {
            $this->logger?->warning('Failed to obtain Jenkins CSRF crumb', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /** @return list<mixed> */
    public function getBuildIds(string $jobPath): array
    {
        $jobUrl = $this->getJobUrl($jobPath);
        $resp = $this->client->get("{$jobUrl}/api/json?tree=builds[id]");
        $data = json_decode($resp->getBody(), true);
        return array_column($data['builds'] ?? [], 'id');
    }

    public function getBuildStatus(string $jobPath, int $buildId): string
    {
        $buildUrl = $this->getBuildUrl($jobPath, $buildId);
        $resp = $this->client->get("{$buildUrl}/api/json?tree=result");
        $data = json_decode($resp->getBody(), true);
        return $data['result'] ?? 'UNKNOWN';
    }

    public function getBuildTimestamp(string $jobPath, int $buildId): string
    {
        $buildUrl = $this->getBuildUrl($jobPath, $buildId);
        $resp = $this->client->get("{$buildUrl}/api/json?tree=timestamp");
        $data = json_decode($resp->getBody(), true);
        $ts = (int) ($data['timestamp'] ?? 0);
        return $ts > 0 ? gmdate('Y-m-d H:i:s', (int) ($ts / 1000)) : '';
    }

    /**
     * 批量获取构建 ID + 时间 + 状态 + git ref/sha（一次 API 调用）。
     *
     * 不吞连接异常：Jenkins 不可用时抛出，让上层区分项目无构建（200 空数组）
     * 与 CI 不可用（502）。
     *
     * @return array<int, array{time: string, status: string, ref: string, sha: string}>
     */
    public function getBuildTimestamps(string $jobPath): array
    {
        $jobUrl = $this->getJobUrl($jobPath);
        $resp = $this->client->get("{$jobUrl}/api/json?tree=builds[number,timestamp,result,actions[lastBuiltRevision[branch[name,SHA1]]]]");
        $data = json_decode($resp->getBody(), true);
        $map = [];
        foreach ($data['builds'] ?? [] as $b) {
            $ts = (int) ($b['timestamp'] ?? 0);
            $rev = $this->extractRevision($b['actions'] ?? []);
            $map[(int) $b['number']] = [
                'time'   => $ts > 0 ? gmdate('Y-m-d H:i:s', (int) ($ts / 1000)) : '',
                'status' => strtolower(($b['result'] ?? null) ?: 'unknown'),
                'ref'    => $rev['ref'] ?? '',
                'sha'    => $rev['sha'] ?? '',
            ];
        }
        return $map;
    }

    /**
     * 从 build actions 中提取 git revision 信息
     * @param list<array<string,mixed>> $actions
     * @return array{ref?: string, sha?: string}
     */
    private function extractRevision(array $actions): array
    {
        foreach ($actions as $action) {
            $branches = $action['lastBuiltRevision']['branch'] ?? null;
            if (!$branches) {
                continue;
            }
            foreach ($branches as $branch) {
                $name = $branch['name'] ?? '';
                $sha  = $branch['SHA1'] ?? '';
                if ($name && $sha) {
                    return ['ref' => $name, 'sha' => $sha];
                }
            }
        }
        return ['ref' => '', 'sha' => ''];
    }

    public function getConsoleOutput(string $jobPath, int $buildId): string
    {
        $buildUrl = $this->getBuildUrl($jobPath, $buildId);
        $resp = $this->client->get("{$buildUrl}/consoleText");
        return $resp->getBody()->getContents();
    }

    /** @return list<array<string,mixed>> */
    public function getSuccessfulBuilds(string $jobPath): array
    {
        $jobUrl = $this->getJobUrl($jobPath);
        $resp = $this->client->get("{$jobUrl}/api/json?tree=builds[id,result,timestamp]");
        $builds = json_decode($resp->getBody(), true)['builds'] ?? [];
        $success = [];
        foreach ($builds as $b) {
            if (($b['result'] ?? '') === 'SUCCESS') {
                $success[] = $b;
            }
        }
        return $success;
    }

    /**
     * 拼 Jenkins job 路径（folder/sub → base/job/folder/job/sub）。
     *
     * 所有入口（直连回退与映射表 job_name）都经过这里。
     *
     * @throws \App\Exceptions\ApiException 400 非法路径
     */
    public function getJobUrl(string $path): string
    {
        $parts = explode('/', str_replace('\\', '/', trim($path)));
        $segments = [];
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            $decoded = $part;
            for ($i = 0; $i < 3; $i++) {
                $next = rawurldecode($decoded);
                if ($next === $decoded) {
                    break;
                }
                $decoded = $next;
            }
            if (
                $decoded === '.' || $decoded === '..'
                || str_contains($decoded, '/') || str_contains($decoded, '\\')
            ) {
                throw new \App\Exceptions\ApiException('Jenkins path contains an invalid segment', 400, null, 'jenkins.invalid_path_segment');
            }
            $segments[] = 'job/' . rawurlencode($decoded);
        }
        if ($segments === []) {
            throw new \App\Exceptions\ApiException('Jenkins path is empty', 400, null, 'jenkins.empty_path');
        }
        return rtrim($this->baseUrl, '/') . '/' . implode('/', $segments);
    }

    private function getBuildUrl(string $jobPath, int $buildId): string
    {
        return $this->getJobUrl($jobPath) . "/{$buildId}";
    }

    /** @return array{url: string}|null */
    private function getLastBuild(string $jobPath): ?array
    {
        $jobUrl = $this->getJobUrl($jobPath);
        $resp = $this->client->get("{$jobUrl}/api/json?tree=lastBuild[url]");
        $data = json_decode($resp->getBody(), true);
        return $data['lastBuild'] ?? null;
    }
}
