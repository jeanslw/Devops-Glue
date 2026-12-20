<?php

namespace App\Service;

use Symfony\Component\Translation\Translator;
use Symfony\Component\Translation\Loader\ArrayLoader;

/**
 * 国际化服务
 * 封装 Symfony Translator，提供便捷的翻译方法
 */
class I18nService
{
    /** API 中文原文片段到翻译键的映射 */
    public const API_MESSAGE_KEYS = [
        '该映射未指定 build_provider（构建源），无法确定使用哪个 CI 构建，请在映射中指定后再试' => 'api.src_001',
        '] 的 URL 不合法：仅支持 http/https，且不允许链路本地等不安全地址' => 'api.src_002',
        'GitLab Token 无效，请检查后台平台连接里的 GitLab Token' => 'api.src_003',
        'GitHub Token 无效，请检查后台平台连接里的 GitHub Token' => 'api.src_004',
        '；请检查 rootless 容器目录属主映射，或改用 named volume。' => 'api.src_005',
        'OAuth 登录模板缺失: templates/oauth_login.html' => 'api.src_006',
        'Gitea Token 无效，请检查后台平台连接里的 Gitea Token' => 'api.src_007',
        '未匹配到任何映射，且 Jenkins 未启用（无法直连），无法确定构建源' => 'api.src_008',
        'build_provider（构建源）不能为空，请指定该映射使用的 CI' => 'api.src_009',
        'DB_DRIVER 必须设为 sqlite 或 mysql，当前: ' => 'api.src_010',
        'Harbor 仓库标识必须是 project/repo 两段式：' => 'api.src_011',
        '数据库迁移锁等待超时，另一进程可能正在迁移，已中止以避免并发竞态' => 'api.src_012',
        'parent_key 只能包含字母、数字、下划线、点和连字符' => 'api.src_013',
        'Swagger file missing / 文档文件丢失' => 'api.src_014',
        'Harbor 分页请求失败，已终止以避免返回不完整列表:' => 'api.src_015',
        '的 tags 响应结构异常，已终止以避免返回不完整列表' => 'api.src_016',
        '字段加密失败（openssl AES-256-GCM）' => 'api.src_017',
        '创建 zip 失败（ZipArchive::open=' => 'api.src_018',
        '无法读取列定义，备份中止（宁可失败也不给不完整备份）' => 'api.src_019',
        'Jenkins 服务不可达（连接失败或 5xx）' => 'api.src_020',
        'build_provider（构建源）不被支持：' => 'api.src_021',
        '非法的 OIDC id_token 有效期: ' => 'api.src_022',
        '写入备份临时 SQL 失败（磁盘满或权限不足）' => 'api.src_023',
        'updatePassword: 未命中用户 ' => 'api.src_024',
        'OIDC 需要 PHP openssl 扩展' => 'api.src_025',
        'Harbor 分页完整性检查失败，已终止:' => 'api.src_026',
        '写入 zip 归档失败（磁盘满或权限不足）' => 'api.src_027',
        '无效的 Pipeline Identity' => 'api.src_028',
        'OIDC: RSA-2048 密钥生成失败' => 'api.src_029',
        'GitHub 服务暂时不可用（HTTP ' => 'api.src_030',
        '没有任何应用表可备份（数据库未初始化？）' => 'api.src_031',
        '该路径存在未启用的映射，已禁用直连回退' => 'api.src_032',
        'Gitea 服务暂时不可用（HTTP ' => 'api.src_033',
        '字段解密失败（密钥不匹配或密文被篡改）' => 'api.src_034',
        'saveMaps: 空数据不做全表清理' => 'api.src_035',
        'updateUser: 未命中用户 ' => 'api.src_036',
        'createUser: 非法用户名 ' => 'api.src_037',
        'OIDC: RSA 公钥参数提取失败' => 'api.src_038',
        'custom_push 构建终态: ' => 'api.src_039',
        'setStatus: 未命中用户 ' => 'api.src_040',
        '查询 Harbor 项目仓库失败：' => 'api.src_041',
        '向 zip 添加 SQL 文件失败' => 'api.src_042',
        '非法的 API 日志写入级别: ' => 'api.src_043',
        'Harbor 列表超过分页上限' => 'api.src_044',
        '，已终止以避免返回不完整结果:' => 'api.src_045',
        '] 填写了凭证但 URL 为空' => 'api.src_046',
        '镜像仓库服务端异常（HTTP ' => 'api.src_047',
        'GitHub 服务不可达: ' => 'api.src_048',
        'Jenkins 路径含非法段' => 'api.src_049',
        '不支持 Build 系统:' => 'api.src_050',
        '备份目录不存在且无法创建：' => 'api.src_051',
        '密文格式损坏（不是有效的 ' => 'api.src_052',
        '不支持的 Git 平台:' => 'api.src_053',
        'Jenkins 路径为空' => 'api.src_054',
        'OIDC: 私钥导出失败' => 'api.src_055',
        '数据库种子自检未通过: ' => 'api.src_056',
        'OIDC: 公钥提取失败' => 'api.src_057',
        '不支持的数据库驱动: ' => 'api.src_058',
        'CI 服务不可用: ' => 'api.src_059',
        'Build 系统 ' => 'api.src_060',
        'Job 不存在: ' => 'api.src_061',
        '存在异常的列名: ' => 'api.src_062',
        '备份文件发布失败：' => 'api.src_063',
        '应用表清单异常: ' => 'api.src_064',
        'zip 扩展不可用' => 'api.src_065',
        ' 初始化失败: ' => 'api.src_066',
        ' 服务不可达: ' => 'api.src_067',
        ' 资源不存在: ' => 'api.src_068',
        '备份目录不可写：' => 'api.src_069',
        '镜像仓库不可用：' => 'api.src_070',
        '，当前支持: ' => 'api.src_071',
        'Git 平台 ' => 'api.src_072',
        '（已注册: ' => 'api.src_073',
        '平台连接 [' => 'api.src_074',
        '日志不可用' => 'api.src_075',
        ' 密文）' => 'api.src_076',
        '（仓库 ' => 'api.src_077',
        '未设置' => 'api.src_078',
        ' 凭证无效或权限不足（HTTP ' => 'api.src_079',
        '），请检查后台平台连接里的凭据' => 'api.src_080',
        '无法识别 Git 平台: ' => 'api.src_081',
        '。如需添加自定义平台，请在 config/settings.php 的 git.custom_providers 中配置。' => 'api.src_082',
        "在 job_git_map 中指定了 git_platform='" => 'api.src_083',
        "'，但该平台尚未配置（已配置的平台: " => 'api.src_084',
        '）。请在后台「平台接入状态」里配置该平台的连接（URL 与 Token）。' => 'api.src_085',
        '。提示：此平台由 DEFAULT_GIT_PLATFORM 兜底识别，Git remote URL 中不含任何平台关键词。' => 'api.src_086',
        '如果你实际部署的是其他平台（如 Gitea），请在 .env 中修改 DEFAULT_GIT_PLATFORM 为正确的平台名。' => 'api.src_087',
        '当前已注册平台: ' => 'api.src_088',
        '镜像仓库 ' => 'api.src_089',
        '表 ' => 'api.src_090',
        '的 tag 列表超过分页上限 ' => 'api.src_091',
        '，已终止以避免返回不完整结果' => 'api.src_092',
        '非法的 API 日志保留天数: ' => 'api.src_093',
        '（允许 1-' => 'api.src_094',
        'OIDC 客户端 [' => 'api.src_095',
        '] 启用时必须同时填写 secret 与 redirect_uri' => 'api.src_096',
        '资源不存在(404)' => 'api.src_097',
        'Harbor服务响应异常(HTTP ' => 'api.src_098',
        'Harbor 服务不可用（已重试' => 'api.src_099',
        '次）: ' => 'api.src_100',
        '触发构建失败(权限不足或 Job 配置错误) HTTP 403，Jenkins 响应: ' => 'api.src_101',
        '触发构建失败(权限不足) HTTP 403，且无法获取 CSRF crumb，Jenkins 响应: ' => 'api.src_102',
        '自定义推送' => 'api.src_104',
    ];

    private Translator $translator;
    private string $defaultLocale;

    public function __construct(string $langDir, string $defaultLocale = 'en')
    {
        $this->defaultLocale = $defaultLocale;
        $this->translator    = new Translator($defaultLocale);
        $this->translator->addLoader('array', new ArrayLoader());

        $this->loadResources($langDir);
    }

    /**
     * 加载语言文件
     */
    private function loadResources(string $langDir): void
    {
        $locales = ['zh_CN', 'en'];
        foreach ($locales as $locale) {
            $dir = $langDir . '/' . $locale;
            if (!is_dir($dir)) {
                continue;
            }

            $files = glob($dir . '/*.php');
            if ($files === false) {
                $files = [];
            }
            foreach ($files as $file) {
                $domain = pathinfo($file, PATHINFO_FILENAME);
                $messages = require $file;
                if (is_array($messages)) {
                    $this->translator->addResource('array', $messages, $locale, $domain);
                }
            }
        }
    }

    /**
     * 翻译单个消息
     *
     * 占位符统一按 `{key}` 归一后再替换。原因：没有 intl 翻译器时 Symfony 的 MessageFormatter
     * 退化为 `strtr($message, $params)`，即把「参数键」当普通子串全局替换——传裸键
     * `['repo' => 'x/y']` 时文案里的 `{repo}` 会被留成 `{x/y}`，还会误伤同名单词
     * （`registry_repository` → `registry_x/ysitory`）。归一后 `repo` 与 `{repo}` 两种写法
     * 都能得到正确文案，且不再误伤单词。
     *
     * @param string $id       翻译键
     * @param array<string,mixed> $params   替换参数（键可写 `repo` 或 `{repo}`）
     * @param string|null $locale 指定语言（null=默认）
     */
    public function trans(string $id, array $params = [], ?string $locale = null): string
    {
        $normalized = [];
        foreach ($params as $key => $value) {
            $key = (string) $key;
            $placeholder = str_starts_with($key, '{') ? $key : '{' . $key . '}';
            $normalized[$placeholder] = is_scalar($value) ? (string) $value : '';
        }

        return $this->translator->trans($id, $normalized, 'messages', $locale ?? $this->defaultLocale);
    }

    /** 错误 detail 的最大字符数 */
    public const DETAIL_MAX_LENGTH = 500;

    /**
     * 构建结构化错误载荷。
     *
     * i18n_key 与 params 下发给前端按界面语言翻译；兼容 message 按请求语言渲染，
     * 仅在兼容开关开启时附带。params.detail 统一截断。
     *
     * @param string $id 翻译键
     * @param array<string,mixed> $params 替换参数
     * @param string|null $locale 兼容 message 的渲染语言
     * @return array<string,mixed>
     */
    public function errorPayload(string $id, array $params = [], ?string $locale = null): array
    {
        if (isset($params['detail']) && is_string($params['detail'])) {
            $params['detail'] = $this->sanitizeDetail($params['detail']);
        }
        $payload = [
            'i18n_key'  => $id,
            'params'    => $params,
        ];
        if ($this->messageCompatEnabled()) {
            $payload['message'] = $this->trans($id, $params, $locale);
        }
        return $payload;
    }

    /**
     * 截断错误 detail（转义交由展示端处理）
     */
    public function sanitizeDetail(string $detail): string
    {
        return mb_substr($detail, 0, self::DETAIL_MAX_LENGTH);
    }

    /**
     * 是否保留兼容 message 字段
     */
    public function messageCompatEnabled(): bool
    {
        $value = \App\Support\EnvFileLoader::envVal('API_ERROR_MESSAGE_COMPAT', 'false');
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * 判断字符串是否为已知翻译键
     */
    public function hasKey(string $id): bool
    {
        return $this->translator->getCatalogue('en')->has($id, 'messages');
    }

    /**
     * 获取指定语言的所有翻译（供前端 API 使用）
     *
     * @return array<string,string>
     */
    public function getAll(string $locale): array
    {
        $catalogue = $this->translator->getCatalogue($locale);
        return $catalogue->all('messages');
    }

    /**
     * 获取所有可用语言
     *
     * @return list<string>
     */
    public function getAvailableLocales(): array
    {
        return ['zh_CN', 'en'];
    }

    public function getDefaultLocale(): string
    {
        return $this->defaultLocale;
    }

    /**
     * 从请求中检测语言
     * 优先级：X-DG-Lang（前端界面语言）> query param ?lang= > Accept-Language > 默认语言
     *
     * 前端把界面语言存在 localStorage，浏览器 Accept-Language 与之无关；
     * 不显式带过来会导致「界面英文、API 报错中文」。
     */
    public function detectLocale(\Psr\Http\Message\ServerRequestInterface $request): string
    {
        $uiLang = $request->getHeaderLine('X-DG-Lang');
        if ($uiLang === 'en') {
            return 'en';
        }
        if (in_array($uiLang, ['zh_CN', 'zh-CN', 'zh'], true)) {
            return 'zh_CN';
        }

        $queryLang = $request->getQueryParams()['lang'] ?? '';
        if ($queryLang === 'en') {
            return 'en';
        }
        if (in_array($queryLang, ['zh_CN', 'zh-CN', 'zh'], true)) {
            return 'zh_CN';
        }


        $acceptLang = $request->getHeaderLine('Accept-Language');
        if ($acceptLang) {
            if (preg_match('/^([a-z]{2})/i', trim($acceptLang), $m)) {
                $lang = strtolower($m[1]);

                if ($lang === 'zh') {
                    return 'zh_CN';
                }
                if ($lang === 'en') {
                    return 'en';
                }
            }
        }

        return $this->defaultLocale;
    }

    /**
     * 按请求语言翻译 API 文案。
     *
     * @param string $message 原始文案
     * @param string|null $locale 目标语言
     */
    public function translateApiMessage(string $message, ?string $locale = null): string
    {
        $locale ??= $this->defaultLocale;
        if ($locale === 'zh_CN') {
            return $message;
        }
        $changed = false;
        foreach (self::API_MESSAGE_KEYS as $needle => $key) {
            if (!str_contains($message, $needle)) {
                continue;
            }
            $translated = $this->trans($key, [], $locale);
            if ($translated !== $key) {
                $message = str_replace($needle, $translated, $message);
                $changed = true;
            }
        }
        // 仅在本条文案确实发生过替换时才归一化全角右括号：
        // 否则未翻译的中文告警（如启动期 env 提示）会被改成「（… )」这种中英混排标点。
        if ($changed) {
            $message = str_replace('）', ')', $message);
        }

        return $message;
    }
}
