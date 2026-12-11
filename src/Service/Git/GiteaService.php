<?php

namespace App\Service\Git;

use App\Service\Logger;
use App\Service\I18nService;

/**
 * Gitea API v1 适配器
 *
 * Gitea 是自建 Git 服务，API 路径为 /api/v1/，认证方式与 GitHub 兼容。
 * 官方文档: https://docs.gitea.com/api/
 */
class GiteaService extends AbstractGitProvider
{
    public function __construct(string $baseUrl, string $token, I18nService $i18n, ?Logger $logger = null)
    {
        $this->i18n = $i18n;
        $this->initClient($baseUrl, ['Authorization' => 'token ' . $token], $logger);
    }

    public function getName(): string
    {
        return 'gitea';
    }

    public function matchUrl(string $url): bool
    {
        return str_contains($url, 'gitea');
    }

    public function getApiVersion(): string
    {
        return 'v1';
    }

    public function getBranches(string $repository): array
    {
        [$owner, $repo] = $this->splitOwnerRepo($repository);
        if ($owner === '' || $repo === '') {
            $this->logger?->warning('Gitea repository path parsing failed', ['repository' => $repository]);
            return [];
        }
        return $this->paginatedList("/api/v1/repos/{$owner}/{$repo}/branches", 'limit');
    }

    public function getTags(string $repository): array
    {
        [$owner, $repo] = $this->splitOwnerRepo($repository);
        if ($owner === '' || $repo === '') {
            $this->logger?->warning('Gitea repository path parsing failed', ['repository' => $repository]);
            return [];
        }
        return $this->paginatedList("/api/v1/repos/{$owner}/{$repo}/tags", 'limit');
    }

    /**
     * @return array{success:bool, message:string}
     */
    public function setCommitStatus(string $repository, string $sha, string $state, string $context, string $description, string $targetUrl = ''): array
    {
        [$owner, $repo] = $this->splitOwnerRepo($repository);
        if ($owner === '' || $repo === '') {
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
        return $this->postStatus("{$this->baseUrl}/api/v1/repos/{$owner}/{$repo}/statuses/{$sha}", $body);
    }
}
