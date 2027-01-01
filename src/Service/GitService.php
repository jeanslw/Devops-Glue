<?php

namespace App\Service;

use App\Service\Git\ProviderRegistry;
use GuzzleHttp\Exception\GuzzleException;

class GitService
{
    private GitRemoteResolver $remoteResolver;
    private ProviderRegistry $registry;
    private ?Logger $logger = null;

    public function __construct(
        GitRemoteResolver $remoteResolver,
        ProviderRegistry $registry,
        ?Logger $logger = null
    ) {
        $this->remoteResolver = $remoteResolver;
        $this->registry = $registry;
        $this->logger = $logger;
    }

    /**
     * Job 绑定仓库的分支列表。
     *
     * @return list<string>
     */
    public function getBranchesForJob(string $jobPath): array
    {
        return $this->fetchListForJob($jobPath, 'branches');
    }

    /**
     * Job 绑定仓库的 tag 列表（CD 构建页可选 tag 作为构建 ref）。
     *
     * 语义与 getBranchesForJob 完全对称：无映射 / 平台无法识别 → 空数组；
     * 平台连接级失败 → 上抛 RuntimeException（不吞成空数组，否则与「仓库确实没有 tag」无法区分）。
     *
     * @return list<string>
     */
    public function getTagsForJob(string $jobPath): array
    {
        return $this->fetchListForJob($jobPath, 'tags');
    }

    /**
     * 一次解析 job 映射，同时取回 branches + tags。
     *
     * 供 CD 构建页 ref 下拉使用：一个请求拿全候选值，省掉一次 job→仓库映射解析与一次平台客户端构造，
     * 且两组值必然来自同一个仓库快照（不会出现分支取 A 仓库、tag 取 B 仓库的错配）。
     * 任一类型查询失败即整体上抛：下拉需要的是完整候选集，只回一半会让用户误判「这个仓库没有 tag」。
     *
     * @return array{branches: list<string>, tags: list<string>}
     */
    public function getRefsForJob(string $jobPath): array
    {
        $map = $this->resolveJobMap($jobPath);
        if ($map === null) {
            return ['branches' => [], 'tags' => []];
        }

        return [
            'branches' => $this->fetchListFromMap($jobPath, $map, 'branches'),
            'tags'     => $this->fetchListFromMap($jobPath, $map, 'tags'),
        ];
    }

    /**
     * @param 'branches'|'tags' $kind 列表类型
     * @return list<string>
     */
    private function fetchListForJob(string $jobPath, string $kind): array
    {
        $map = $this->resolveJobMap($jobPath);
        if ($map === null) {
            return [];
        }

        return $this->fetchListFromMap($jobPath, $map, $kind);
    }

    /**
     * 解析 Job 的 Git 映射，并判定平台是否可用。
     *
     * 返回 null = 调用方按空集处理（无映射记录，或自动识别出的平台未注册）；
     * 抛 RuntimeException = 配置错误必须让用户看见（job_git_map 手动指定了未配置的平台）。
     *
     * @return array<string,mixed>|null
     */
    private function resolveJobMap(string $jobPath): ?array
    {
        $map = $this->remoteResolver->getByJobName($jobPath);
        if (!$map) {
            $this->logger?->warning("Git mapping not found for job", ['job' => $jobPath]);
            return null;
        }

        $platform       = $map['git_platform'];
        $platformSource = $map['platform_source'] ?? 'auto';


        if ($platform === 'unknown' || !$this->registry->isRegistered($platform)) {
            if ($platformSource === 'manual') {
                $registered = implode(', ', $this->registry->getRegisteredNames());
                throw new \RuntimeException(
                    "Job '{$jobPath}' in job_git_map specifies git_platform='{$platform}', " .
                    "but the platform is not configured (configured platforms: {$registered}). " .
                    "In the admin \"Platform Connection Status\" page, configure the platform connection (URL and Token)."
                );
            }

            $this->logger?->warning("Git platform is not registered or cannot be identified", [
                'job'      => $jobPath,
                'platform' => $platform,
            ]);
            return null;
        }

        return $map;
    }

    /**
     * 按已确认可用的映射查询列表：branches / tags 共用平台客户端构造与错误处理，只差一个 provider 方法。
     *
     * @param array<string,mixed> $map  GitRemoteResolver 解析出的映射
     * @param 'branches'|'tags'   $kind 列表类型
     * @return list<string>
     */
    private function fetchListFromMap(string $jobPath, array $map, string $kind): array
    {
        $platform        = (string) $map['git_platform'];
        $detectionMethod = $map['detection_method'] ?? 'exact';

        $provider = $this->registry->create($platform);
        $repo     = $this->parseRepositoryPath((string) ($map['git_remote'] ?? ''), $platform);

        try {
            $list = $kind === 'tags' ? $provider->getTags($repo) : $provider->getBranches($repo);
            return array_values($list);
        } catch (GuzzleException $e) {
            $failure = $this->failureText($platform, $kind);

            $this->logger?->error($kind === 'tags' ? "{$platform} tag query failed" : "{$platform} branch query failed", [
                'job'              => $jobPath,
                'repository'       => $repo,
                'detection_method' => $detectionMethod,
                'error'            => $e->getMessage(),
            ]);

            $message = $failure . ': ' . $e->getMessage();

            if ($detectionMethod === 'fallback') {
                $message .= ". Note: this platform was inferred from DEFAULT_GIT_PLATFORM; "
                          . "the Git remote URL contains no platform keyword. "
                          . "If the actual deployment uses another platform (for example Gitea), "
                          . "set DEFAULT_GIT_PLATFORM in .env to the correct platform name. "
                          . "Currently registered platforms: " . implode(', ', $this->registry->getRegisteredNames());
            }

            throw new \RuntimeException($message, $e->getCode(), $e);
        }
    }

    /**
     * 查询失败文案。
     *
     * 分支沿用既有措辞「GitLab 分支查询失败」不变（异常文案按它检索）；
     * tag 是英文词，与平台名之间留一个空格。
     *
     * @param 'branches'|'tags' $kind 列表类型
     */
    private function failureText(string $platform, string $kind): string
    {
        return $kind === 'tags' ? "{$platform} tag query failed" : "{$platform} branch query failed";
    }

    private function parseRepositoryPath(string $remoteUrl, string $platform): string
    {
        $path = \App\Helper\GitRemote::extractPath($remoteUrl);
        if ($path === null) {
            return '';
        }



        return $platform === 'gitlab' ? urlencode($path) : $path;
    }
}
