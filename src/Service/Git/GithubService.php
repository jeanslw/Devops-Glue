<?php

namespace App\Service\Git;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\ServerException;
use App\Service\Logger;
use App\Service\I18nService;

class GithubService implements GitProviderInterface
{
    private Client $client;
    private string $baseUrl;
    private ?Logger $logger;
    private I18nService $i18n;

    private const MAX_PAGES = 20; // 最多 2000 条分支，防止极端仓库触发 rate limit
    private const PER_PAGE  = 100;

    public function __construct(string $baseUrl, string $token, I18nService $i18n, ?Logger $logger = null)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->logger  = $logger;
        $this->i18n    = $i18n;
        $this->client  = new Client([
            'headers' => [
                'Authorization'        => 'token ' . $token,
                'Accept'               => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => '2022-11-28',
            ],
            'timeout'         => 15,
            'connect_timeout' => 10,
        ]);
    }

    public function getName(): string
    {
        return 'github';
    }

    public function matchUrl(string $url): bool
    {
        return str_contains($url, 'github.com') || str_contains($url, 'github');
    }

    public function getApiVersion(): string
    {
        return 'v3';
    }

    public function getBranches(string $repository): array
    {
        $parts = explode('/', $repository, 2);
        $owner = $parts[0];
        $repo  = $parts[1] ?? '';
        if (empty($owner) || empty($repo)) {
            $this->logger?->warning('GitHub repository path parsing failed', ['repository' => $repository]);
            return [];
        }
        return $this->paginatedList("/repos/{$owner}/{$repo}/branches", 'name');
    }

    public function getTags(string $repository): array
    {
        $parts = explode('/', $repository, 2);
        $owner = $parts[0];
        $repo  = $parts[1] ?? '';
        if (empty($owner) || empty($repo)) {
            $this->logger?->warning('GitHub repository path parsing failed', ['repository' => $repository]);
            return [];
        }
        return $this->paginatedList("/repos/{$owner}/{$repo}/tags", 'name');
    }

    /**
     * @return array{success:bool, message:string}
     */
    public function setCommitStatus(string $repository, string $sha, string $state, string $context, string $description, string $targetUrl = ''): array
    {
        $parts = explode('/', $repository, 2);
        $owner = $parts[0];
        $repo  = $parts[1] ?? '';
        if (empty($owner) || empty($repo)) {
            return ['success' => false, 'message' => $this->i18n->trans('git.repo_path_invalid')];
        }
        $body = [
            'state'       => $state === 'failed' ? 'failure' : $state,
            'description' => $description,
            'context'     => $context,
        ];
        if ($targetUrl) {
            $body['target_url'] = $targetUrl;
        }

        $result = $this->request('POST', "/repos/{$owner}/{$repo}/statuses/{$sha}", ['json' => $body]);
        $ok = !isset($result['error']);
        return ['success' => $ok, 'message' => $ok ? $this->i18n->trans('git.status_written') : ($result['error'] ?? $this->i18n->trans('git.writeback_failed'))];
    }

    /**
     * 通用分页列表获取
     * @return list<string>
     */
    private function paginatedList(string $path, string $key): array
    {
        $all = [];
        $page = 1;
        do {
            $fullPath = "{$path}?per_page=" . self::PER_PAGE . "&page={$page}";
            $data = $this->request('GET', $fullPath);
            if (isset($data['error']) || empty($data)) {
                break;
            }
            $all = array_merge($all, array_column($data, $key));
            $page++;
        } while (count($data) === self::PER_PAGE && $page <= self::MAX_PAGES);

        if ($page > self::MAX_PAGES) {
            $this->logger?->warning('GitHub list reached the maximum page limit', [
                'path' => $path, 'max_pages' => self::MAX_PAGES, 'total' => count($all),
            ]);
        }
        return $all;
    }

    /**
     * @return array{project_id:mixed, web_url:string, path_with_namespace:string}|null
     */
    public function getProjectMeta(string $owner, string $repo): ?array
    {
        $data = $this->request('GET', "/repos/{$owner}/{$repo}");
        if (isset($data['error']) || empty($data['id'])) {
            return null;
        }
        return [
            'project_id'          => $data['id'],
            'web_url'             => $data['html_url'] ?? '',
            'path_with_namespace' => $data['full_name'] ?? '',
        ];
    }

    /**
     * @return array{project_id:mixed, web_url:string, path_with_namespace:string}|null
     */
    public function searchProject(string $keyword): ?array
    {
        if (strlen($keyword) < 2) {
            return null;
        }
        $searchEncoded = urlencode($keyword);
        $data = $this->request('GET', "/search/repositories?q={$searchEncoded}&per_page=5");
        if (isset($data['error'])) {
            return null;
        }
        $items = $data['items'] ?? [];
        if (is_array($items) && count($items) > 0) {
            return $this->formatProjectMeta($items[0]);
        }
        return null;
    }

    /**
     * @param array<string,mixed> $data
     * @return array{project_id:mixed, web_url:string, path_with_namespace:string}
     */
    private function formatProjectMeta(array $data): array
    {
        return [
            'project_id'          => $data['id'],
            'web_url'             => $data['html_url'] ?? '',
            'path_with_namespace' => $data['full_name'] ?? '',
        ];
    }

    /**
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private function request(string $method, string $uri, array $options = []): array
    {
        try {
            $fullUrl = $this->baseUrl . '/' . ltrim($uri, '/');
            $response = $this->client->request($method, $fullUrl, $options);
            $body = (string) $response->getBody();
            return json_decode($body, true) ?? [];
        } catch (ConnectException | ServerException $e) {
            $this->logger?->warning('GitHub platform unreachable', [
                'method' => $method,
                'uri'    => $uri,
                'error'  => $e->getMessage(),
            ]);
            throw new \RuntimeException('GitHub service unreachable: ' . $e->getMessage(), 0, $e);
        } catch (GuzzleException $e) {
            $this->logger?->warning('GitHub API request failed', [
                'method' => $method,
                'uri'    => $uri,
                'error'  => $e->getMessage(),
            ]);
            return ['error' => $e->getMessage(), 'code' => $e->getCode()];
        }
    }
}
