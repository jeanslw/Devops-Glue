<?php

namespace App\Service;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;

class HarborService
{
    private Client $client;
    private ?string $apiVersion = null;
    private ?string $specificVersion = null;
    private ?Logger $logger = null;
    private \PDO $pdo;

    public function __construct(Client $harborClient, \PDO $pdo, private I18nService $i18n, ?Logger $logger = null)
    {
        $this->client = $harborClient;
        $this->pdo    = $pdo;
        $this->logger = $logger;
    }

    /**
     * 获取当前探测到的 Harbor API 版本（v1 或 v2）
     */
    public function getApiVersion(): ?string
    {
        try {
            return $this->detectApiVersion();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 获取 Harbor 具体版本号（如 '2.0.6'），探测失败返回 null。
     * 惰性求值，首次探测后缓存（1h TTL）。
     */
    public function getHarborVersion(): ?string
    {
        try {
            return $this->detectHarborVersion();
        } catch (\Throwable $e) {
            $this->logger?->warning('Harbor version detection failed', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * 判断当前 Harbor 是否支持机器人账户调用 REST API。
     *
     * Harbor 演进历史（据官方文档/发布说明）：
     *  - v1.x ~ v2.1.x：机器人账户令牌为 JWT（legacy），仅可用于 Docker/Helm CLI，不能调用 REST API。
     *  - v2.2.0 起：机器人账户改为 secret，可用 Basic Auth 调用 REST API。
     * 版本边界为 v2.2.0。
     *
     * @return string 'supported'（>= 2.2.0）| 'unsupported'（< 2.2.0）| 'unknown'（版本探测失败）
     */
    public function getRobotAccountSupport(): string
    {
        $version = $this->getHarborVersion();
        if ($version === null) {
            return 'unknown';
        }
        return version_compare($version, '2.2.0', '>=') ? 'supported' : 'unsupported';
    }

    /**
     * 惰性探测 Harbor 具体版本号（缓存 1h）。
     */
    private function detectHarborVersion(): ?string
    {
        if ($this->specificVersion !== null) {
            return $this->specificVersion;
        }

        $cacheKey = \App\Config\AppConfig::CACHE_KEY_HARBOR_SPECIFIC_VERSION;
        try {
            $pdo = $this->pdo;
            $row = $pdo->prepare("SELECT value FROM " . \App\Config\AppConfig::TABLE_CACHE . " WHERE cache_key = ? AND expires_at > ?");
            $row->execute([$cacheKey, time()]);
            $cached = $row->fetch();
            if ($cached && (string) $cached['value'] !== '') {
                $this->specificVersion = $cached['value'];
                return $this->specificVersion;
            }
        } catch (\Exception $e) {
        }

        $version = $this->probeHarborVersion();

        if ($version !== null) {
            try {
                $pdo = $this->pdo;
                $sql = \App\Service\Database::sqlUpsert(\App\Config\AppConfig::TABLE_CACHE, 'cache_key, value, expires_at', '?, ?, ?');
                $pdo->prepare($sql)->execute([$cacheKey, $version, time() + \App\Config\AppConfig::TTL_CACHE]);
            } catch (\Exception $e) {
            }
        }

        return $this->specificVersion = $version;
    }

    /**
     * 通过 systeminfo 端点探测具体版本号：
     *  1. 依次尝试 /api/v2.0/systeminfo（v2.x）与 /api/systeminfo（v1.x）。
     *  2. 每个端点先匿名探测（2.0.6 等低版本 systeminfo 无需登录），再带认证重试（高版本可能需要登录）。
     */
    private function probeHarborVersion(): ?string
    {
        $paths = [
            '/api/v2.0/systeminfo',
            '/api/systeminfo',
        ];


        $failures = [];
        $baseUri  = (string) $this->client->getConfig('base_uri');

        foreach ($paths as $path) {
            $clients = [
                'anonymous'     => $this->makeAnonymousClient(),
                'authenticated' => $this->client,
            ];
            foreach ($clients as $kind => $client) {
                try {
                    $res = $client->get($path, ['http_errors' => false]);
                    $code = $res->getStatusCode();
                    if ($code < 200 || $code >= 300) {
                        $failures[] = ['path' => $path, 'kind' => $kind, 'http_code' => $code];
                        $this->logger?->debug('Harbor systeminfo candidate endpoint missed (HTTP ' . $code . '), trying the next candidate', [
                            'path' => $path, 'kind' => $kind, 'http_code' => $code,
                        ]);
                        continue;
                    }
                    $data = json_decode((string) $res->getBody(), true);
                    $version = $this->normalizeHarborVersion((string) ($data['harbor_version'] ?? ''));
                    if ($version !== null) {
                        $this->logger?->info('Harbor version detection succeeded', [
                            'path' => $path, 'kind' => $kind, 'version' => $version,
                        ]);
                        return $version;
                    }
                } catch (\Throwable $e) {
                    $failures[] = ['path' => $path, 'kind' => $kind, 'error' => $e->getMessage()];
                    $this->logger?->debug('Harbor systeminfo candidate endpoint unreachable, trying the next candidate', [
                        'path' => $path, 'kind' => $kind, 'error' => $e->getMessage(),
                    ]);
                }
            }
        }



        $base = rtrim($baseUri, '/');
        $this->logger?->warning(
            'Harbor version detection failed: neither the /api/v2.0/systeminfo nor the /api/systeminfo candidate endpoint is available. '
            . "If the reason contains \"Failed to connect / Couldn't connect\", verify that the Harbor service is running and that "
            . 'the host and port of the Harbor connection URL (' . $base . ') are reachable (port 80 may be omitted).',
            ['base_url' => $base, 'attempts' => $failures]
        );
        return null;
    }

    /**
     * 构造不带认证的匿名客户端（systeminfo 探测优先匿名，避免凭证错误导致探测失败）。
     */
    private function makeAnonymousClient(): Client
    {
        return new Client([
            'base_uri'        => $this->client->getConfig('base_uri'),
            'headers'         => ['Accept' => 'application/json'],
            'connect_timeout' => 5,
            'timeout'         => 10,
            'http_errors'     => false,
        ]);
    }

    /**
     * 规范化 Harbor 版本号：'v2.0.6-f5884625' 输出 '2.0.6'；'v1.10.1' 输出 '1.10.1'。
     * 无法识别的格式返回 null。
     */
    private function normalizeHarborVersion(string $raw): ?string
    {
        $v = trim($raw);
        if ($v === '') {
            return null;
        }
        $v = ltrim($v, 'vV');
        if (($pos = strpos($v, '-')) !== false) {
            $v = substr($v, 0, $pos);
        }
        return preg_match('/^\d+(\.\d+){1,2}$/', $v) ? $v : null;
    }

    /**
     * 自动探测 Harbor API 版本（惰性求值，首次调用后缓存）
     *
     * 策略：
     *  1. 先尝试 v2.0 端点 /api/v2.0/projects
     *  2. 返回 HTTP 404：回退 v1
     *  3. 返回 401/403：判定为 v2（认证问题，端点存在）
     *  4. 网络不通：再尝试 v1 端点 /api/projects
     *  5. 全部失败：默认 v2
     */
    private function detectApiVersion(): string
    {
        if ($this->apiVersion !== null) {
            return $this->apiVersion;
        }


        try {
            $pdo = $this->pdo;
            $row = $pdo->prepare("SELECT value FROM " . \App\Config\AppConfig::TABLE_CACHE . " WHERE cache_key = '" . \App\Config\AppConfig::CACHE_KEY_HARBOR_VERSION . "' AND expires_at > ?");
            $row->execute([time()]);
            $cached = $row->fetch();
            if ($cached) {
                $this->apiVersion = (string) $cached['value'];
                return $this->apiVersion;
            }
        } catch (\Exception $e) {
        }


        $version = 'v2';
        // v2 探测失败时用的缓存时长：稳定结论（v2）用正常 TTL，不稳定结论用短 TTL 以便自愈。
        $ttl = \App\Config\AppConfig::TTL_CACHE;

        try {
            $this->client->get('/api/v2.0/projects', [
                'http_errors' => true,
                'query'       => ['page_size' => 1],
            ]);
            $version = 'v2';
            $this->logger?->info('Harbor version detected: v2.0');
        } catch (ClientException $e) {
            $code = $e->getResponse()->getStatusCode();

            if ($code === 404) {
                // v2 路径返回 404：可能是 v1 Harbor，也可能是地址瞬时不可达 / 被反代挡掉。
                // 按 v1 处理，但只用短 TTL 缓存，避免一次误判把整张 Harbor 集成长期降级成 v1。
                $version = 'v1';
                $ttl = \App\Config\AppConfig::TTL_CACHE_SHORT;
                $this->logger?->warning('Harbor v2 probe returned 404, using v1 for now (short TTL, self-heal pending)', [
                    'http_code' => $code,
                ]);
            } else {
                // 401/403 等说明 v2 端点存在且可达，直接判 v2（稳定结论，正常 TTL）。
                $version = 'v2';
                $this->logger?->debug('Harbor v2 probe response', [
                    'http_code' => $code,
                    'detected'  => 'v2',
                ]);
            }
        } catch (\Throwable $e) {
            // 网络异常 / 超时等：v2 不可达不代表它是 v1，不要据此误判 v1。
            // 默认 v2，并用短 TTL 缓存，下次请求立即重探，而非长期锁定错误结论。
            $version = 'v2';
            $ttl = \App\Config\AppConfig::TTL_CACHE_SHORT;
            $this->logger?->warning('Harbor v2 probe network error, defaulting to v2 (short TTL, retry pending)', [
                'error' => $e->getMessage(),
            ]);
        }

        $this->apiVersion = $version;

        try {
            $pdo = $this->pdo;
            $sql = \App\Service\Database::sqlUpsert(\App\Config\AppConfig::TABLE_CACHE, 'cache_key, value, expires_at', '?, ?, ?');
            $pdo->prepare($sql)->execute([\App\Config\AppConfig::CACHE_KEY_HARBOR_VERSION, $version, time() + $ttl]);
        } catch (\Exception $e) {
        }
        return $this->apiVersion;
    }

    /**
     * 统一请求，带重试：4xx 不重试，5xx/网络错误最多重试 2 次
     *
     * @param string             $method
     * @param string             $uri
     * @param array<string,mixed> $options
     * @return array<int|string,mixed>
     */
    private function request(string $method, string $uri, array $options = []): array
    {
        $maxRetries = 2;
        $lastException = null;

        for ($attempt = 0; $attempt <= $maxRetries; $attempt++) {
            try {
                $res = $this->client->request($method, $uri, array_merge($options, ['http_errors' => true]));
                $body = $res->getBody()->getContents();
                if (empty($body)) {
                    return ['status' => 'ok'];
                }
                $data = json_decode($body, true);
                if (!is_array($data)) {
                    return ['error' => $this->i18n->trans('registry.harbor_bad_response')];
                }

                if ($attempt > 0) {
                    $this->logger?->info('Harbor request retry succeeded', [
                        'method' => $method,
                        'uri'    => $uri,
                        'attempt' => $attempt + 1,
                    ]);
                }
                return $data;
            } catch (ClientException $e) {
                $code = $e->getResponse()->getStatusCode();

                if ($code && $code < 500) {
                    $msg = $code === 404 ? "Resource not found (404)" : "Harbor service returned an error (HTTP {$code})";
                    $this->logger?->warning('Harbor request failed', [
                        'method'    => $method,
                        'uri'       => $uri,
                        'http_code' => $code,
                        'message'   => $msg,
                    ]);
                    return ['error' => $msg, 'http_code' => $code];
                }

                $lastException = $e;
                $this->logger?->warning('Harbor server error, retrying', [
                    'method'    => $method,
                    'uri'       => $uri,
                    'http_code' => $code,
                    'attempt'   => $attempt + 1,
                ]);
            } catch (\Throwable $e) {
                $lastException = $e;
                $this->logger?->warning('Harbor network error, retrying', [
                    'method'  => $method,
                    'uri'     => $uri,
                    'error'   => $e->getMessage(),
                    'attempt' => $attempt + 1,
                ]);
            }

            if ($attempt < $maxRetries) {
                usleep(($attempt + 1) * 200000);
            }
        }





        $this->logger?->error('Harbor request retries exhausted', [
            'method' => $method,
            'uri'    => $uri,
            'error'  => $lastException->getMessage(),
        ]);
        throw new \RuntimeException(
            'Harbor service unavailable (retried ' . $maxRetries . ' times): ' . $lastException->getMessage(),
            0,
            $lastException
        );
    }

    /**
     * 通用分页获取：自动翻页直到数据不足 pageSize 或达到最大页数限制
     *
     * @param string $path 请求路径
     * @param int $pageSize 每页数量
     * @param int $maxPages 最大页数（安全阀）
     * @param callable(array<int|string,mixed>): array<int|string,mixed> $extract 提取回调：返回该页的业务数据
     * @param array<string,mixed> $extraQuery 额外的 query 参数（如 with_tag, project_id）
     * @param bool $unique 返回前是否对元素去重（仅适用标量元素；元素为数组时传 false）
     * @return array<int|string,mixed>
     */
    private function paginatedGet(string $path, int $pageSize, int $maxPages, callable $extract, array $extraQuery = [], bool $unique = true): array
    {
        $all = [];
        $page = 1;

        do {
            $query = array_merge(['page_size' => $pageSize, 'page' => $page], $extraQuery);
            $data = $this->request('GET', $path, ['query' => $query]);

            if (isset($data['error'])) {
                if ($page === 1) {
                    return $data;
                }
                // 已拉取的页面不是完整结果，不能交给依赖全量列表的清理与校验逻辑。
                throw new \App\Exceptions\ApiException(
                    "Harbor pagination request failed; stopped to avoid returning an incomplete list: {$path} (page {$page})",
                    502,
                    null,
                    'harbor.pagination_failed',
                    ['path' => $path, 'page' => $page]
                );
            }

            if (empty($data)) {
                break;
            }

            $items = $extract($data);
            $all = array_merge($all, $items);
            $page++;
        } while (count($data) === $pageSize && $page <= $maxPages);


        if ($page > $maxPages && count($data) === $pageSize) {
            $checkQuery = array_merge(['page_size' => $pageSize, 'page' => $maxPages + 1], $extraQuery);
            $checkData = $this->request('GET', $path, ['query' => $checkQuery]);
            if (isset($checkData['error'])) {
                throw new \App\Exceptions\ApiException(
                    "Harbor pagination integrity check failed; stopped: {$path} (page " . ($maxPages + 1) . ')',
                    502,
                    null,
                    'harbor.pagination_integrity_failed',
                    ['path' => $path, 'page' => $maxPages + 1]
                );
            }
            if (!empty($checkData)) {
                throw new \App\Exceptions\ApiException(
                    "Harbor list exceeded the pagination limit {$maxPages}; stopped to avoid returning incomplete results: {$path}",
                    502,
                    null,
                    'harbor.pagination_limit_exceeded',
                    ['max' => $maxPages, 'path' => $path]
                );
            }
        }

        return $unique ? array_values(array_unique($all)) : array_values($all);
    }

    /**
     * 获取项目名称列表（自动翻页，上限 1000 个项目）
     *
     * @return array<int|string,mixed>
     */
    public function getProjects(): array
    {
        $version = $this->detectApiVersion();
        $path = ($version === 'v2') ? '/api/v2.0/projects' : '/api/projects';
        $pageSize = 100;
        $maxPages = 10;
        return $this->paginatedGet($path, $pageSize, $maxPages, function ($page) {
            return array_column($page, 'name');
        });
    }

    /**
     * 获取指定项目下的仓库名称列表（已去掉项目前缀，自动翻页上限 1000 个）
     *
     * @return array<int|string,mixed>
     */
    public function getRepositories(string $project): array
    {
        $version = $this->detectApiVersion();
        $pageSize = 100;
        $maxPages = 10;

        if ($version === 'v2') {
            $encodedProject = rawurlencode($project);
            $path = "/api/v2.0/projects/{$encodedProject}/repositories";
            return $this->paginatedGet($path, $pageSize, $maxPages, function ($page) use ($project) {
                $prefix = $project . '/';
                return array_map(function ($repo) use ($prefix) {
                    $name = $repo['name'] ?? '';
                    return str_starts_with($name, $prefix) ? substr($name, strlen($prefix)) : $name;
                }, $page);
            });
        }

        // v1: 先根据项目名找到 project_id
        $projectsData = $this->request('GET', '/api/projects', ['query' => ['name' => $project]]);
        if (isset($projectsData['error'])) {
            return $projectsData;
        }
        $projectId = null;
        foreach ($projectsData as $p) {
            if (($p['name'] ?? '') === $project) {
                $projectId = $p['project_id'] ?? null;
                break;
            }
        }
        if (!$projectId) {
            return ['error' => "Project '{$project}' does not exist"];
        }
        return $this->paginatedGet('/api/repositories', $pageSize, $maxPages, function ($page) {
            return array_column($page, 'name');
        }, ['project_id' => $projectId]);
    }

    /**
     * 获取指定仓库的 tag 名称列表（自动翻页，上限 2000 个 tag）
     *
     * @return array<int|string,mixed>
     */
    public function getTags(string $project, string $repository): array
    {
        $details = $this->getTagDetails($project, $repository);
        if (isset($details['error'])) {
            return $details;
        }
        $names = [];
        foreach ($details as $d) {
            if (is_array($d)) {
                if (!empty($d['name'])) {
                    $names[] = $d['name'];
                }
            } elseif (is_string($d) && $d !== '') {
                $names[] = $d;
            }
        }
        return $names;
    }

    /**
     * 获取指定仓库的 tag 详情列表（自动翻页，上限 2000 个 tag）
     *
     * v2 每个元素为 {name, digest, size_bytes, push_time, pull_time, scan_status,
     * scan_severity, vuln_critical, vuln_high, vuln_medium, vuln_low, vuln_fixable}；
     * v1 tags 端点不提供详情字段，返回纯名称列表。
     *
     * @return array<int|string,mixed>
     */
    public function getTagDetails(string $project, string $repository): array
    {
        $version = $this->detectApiVersion();
        $pageSize = 100;
        $maxPages = 20;

        if ($version === 'v2') {
            $path = $this->encodeV2RepoPath($project, $repository, 'artifacts');
            $extraQuery = ['with_tag' => 'true', 'with_scan_overview' => 'true'];
            $details = $this->paginatedGet($path, $pageSize, $maxPages, function ($page) {
                $tags = [];
                foreach ($page as $artifact) {
                    if (!is_array($artifact)) {
                        continue;
                    }
                    $scan = $this->scanOverviewFields($artifact);
                    $digest = (string) ($artifact['digest'] ?? '');
                    $sizeBytes = (int) ($artifact['size'] ?? 0);
                    $artPush = (string) ($artifact['push_time'] ?? '');
                    $artPull = (string) ($artifact['pull_time'] ?? '');
                    foreach ($artifact['tags'] ?? [] as $tag) {
                        $name = is_array($tag) ? (string) ($tag['name'] ?? '') : '';
                        if ($name === '') {
                            continue;
                        }
                        $tags[] = [
                            'name'          => $name,
                            'digest'        => $digest,
                            'size_bytes'    => $sizeBytes,
                            'push_time'     => (string) ($tag['push_time'] ?? '') ?: $artPush,
                            'pull_time'     => (string) ($tag['pull_time'] ?? '') ?: $artPull,
                            'scan_status'   => $scan['scan_status'],
                            'scan_severity' => $scan['scan_severity'],
                            'vuln_critical' => $scan['vuln_critical'],
                            'vuln_high'     => $scan['vuln_high'],
                            'vuln_medium'   => $scan['vuln_medium'],
                            'vuln_low'      => $scan['vuln_low'],
                            'vuln_fixable'  => $scan['vuln_fixable'],
                        ];
                    }
                }
                return $tags;
            }, $extraQuery, false);

            if (isset($details['error'])) {
                return $details;
            }
            $byName = [];
            foreach ($details as $d) {
                if (is_array($d) && isset($d['name']) && !isset($byName[$d['name']])) {
                    $byName[$d['name']] = $d;
                }
            }
            return array_values($byName);
        }

        // v1
        $fullRepoName = $project . '/' . $repository;
        $encodedRepoName = rawurlencode($fullRepoName);
        $path = "/api/repositories/{$encodedRepoName}/tags";
        return $this->paginatedGet($path, $pageSize, $maxPages, function ($page) {
            return array_column($page, 'name');
        });
    }

    /**
     * 构造 v2 仓库路径：项目单次编码，仓库名双重编码，tag 单次编码。
     * 仓库名进入控制器时已由路由解码还原为含 `/` 的短名，Harbor v2 要求双重编码。
     */
    private function encodeV2RepoPath(string $project, string $repository, string $suffix = ''): string
    {
        $encodedProject = rawurlencode($project);
        $encodedRepo = rawurlencode(rawurlencode($repository));
        $path = "/api/v2.0/projects/{$encodedProject}/repositories/{$encodedRepo}";
        if ($suffix !== '') {
            $path .= '/' . $suffix;
        }
        return $path;
    }

    /**
     * 提取 artifact 的扫描概览：状态 / 严重度 / 各级漏洞数与可修复数；未扫描时全部留空
     *
     * @param array<string,mixed> $artifact
     * @return array{scan_status:string,scan_severity:string,vuln_critical:int,vuln_high:int,vuln_medium:int,vuln_low:int,vuln_fixable:int}
     */
    private function scanOverviewFields(array $artifact): array
    {
        $empty = [
            'scan_status' => '', 'scan_severity' => '',
            'vuln_critical' => 0, 'vuln_high' => 0, 'vuln_medium' => 0, 'vuln_low' => 0, 'vuln_fixable' => 0,
        ];
        $overview = $artifact['scan_overview'] ?? null;
        if (!is_array($overview)) {
            return $empty;
        }
        foreach ($overview as $report) {
            if (!is_array($report)) {
                continue;
            }
            $summary = is_array($report['summary'] ?? null) ? $report['summary'] : [];
            $levels = is_array($summary['summary'] ?? null) ? $summary['summary'] : [];
            return [
                'scan_status'   => (string) ($report['scan_status'] ?? ''),
                'scan_severity' => (string) ($report['severity'] ?? ''),
                'vuln_critical' => (int) ($levels['Critical'] ?? 0),
                'vuln_high'     => (int) ($levels['High'] ?? 0),
                'vuln_medium'   => (int) ($levels['Medium'] ?? 0),
                'vuln_low'      => (int) ($levels['Low'] ?? 0),
                'vuln_fixable'  => (int) ($summary['fixable'] ?? 0),
            ];
        }
        return $empty;
    }

    /**
     * @return array<int|string,mixed>
     */
    public function scanArtifact(string $project, string $repository, string $tag): array
    {
        $version = $this->detectApiVersion();
        if ($version === 'v2') {
            $encodedTag = rawurlencode($tag);
            $path = $this->encodeV2RepoPath($project, $repository, "artifacts/{$encodedTag}/scan");
            return $this->request('POST', $path);
        }

        $fullRepo = $project . '/' . $repository;
        $encodedRepo = rawurlencode($fullRepo);
        $encodedTag  = rawurlencode($tag);
        $path = "/api/repositories/{$encodedRepo}/tags/{$encodedTag}/scan";
        return $this->request('POST', $path);
    }

    /**
     * @return array<int|string,mixed>
     */
    public function getScanReport(string $project, string $repository, string $tag): array
    {
        $version = $this->detectApiVersion();
        if ($version === 'v2') {
            $encodedTag = rawurlencode($tag);
            $path = $this->encodeV2RepoPath($project, $repository, "artifacts/{$encodedTag}/additions/vulnerabilities");
            $data = $this->request('GET', $path);
            if (isset($data['error'])) {
                return $data;
            }

            foreach ($data as $key => $value) {
                if (str_contains((string) $key, 'vulnerability') && is_array($value)) {
                    return $value;
                }
            }
            return $data;
        }
        $fullRepo = $project . '/' . $repository;
        $encodedRepo = rawurlencode($fullRepo);
        $encodedTag  = rawurlencode($tag);
        $path = "/api/repositories/{$encodedRepo}/tags/{$encodedTag}/scan";
        return $this->request('GET', $path);
    }
}
