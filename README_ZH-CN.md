# Devops-Glue API
Devops-Glue 是面向现有工具链的集成与追溯 API，基于 Slim4 为小团队打造的轻量级 CI 管理服务，专为小团队设计的持续集成/持续交付数据聚合平台。

> **[中文](README_ZH-CN.md) | [English](README.md)**

[![Releases](https://img.shields.io/github/v/release/jeanslw/Devops-Glue?style=flat-square&label=Release)](https://github.com/jeanslw/Devops-Glue/releases/latest)
[![CI Pipeline](https://github.com/jeanslw/Devops-Glue/actions/workflows/ci.yml/badge.svg)](https://github.com/jeanslw/Devops-Glue/actions/workflows/ci.yml)
[![Security Check](https://github.com/jeanslw/Devops-Glue/actions/workflows/security.yml/badge.svg)](https://github.com/jeanslw/Devops-Glue/actions/workflows/security.yml)
[![Last Commit](https://img.shields.io/github/last-commit/jeanslw/Devops-Glue?style=flat-square&label=Last%20Commit)](https://github.com/jeanslw/Devops-Glue/commits/main/)
[![Docker Tag](https://img.shields.io/docker/v/jeanslw/devops-glue/latest?label=version&logo=docker)](https://hub.docker.com/r/jeanslw/devops-glue)
[![Docker Pulls](https://img.shields.io/docker/pulls/jeanslw/devops-glue)](https://hub.docker.com/r/jeanslw/devops-glue)
[![Paired](https://img.shields.io/badge/Paired-Devops__CD-green?logo=python)](https://gitee.com/jeanslw/devops_cd)

## 为什么选择 Devops-Glue + CD？

> 🔗 **优先建立构建物追溯能力**：将构建产物关联到 CI 流程和 Git 源码，再延伸到镜像仓库与部署。  
> 🔧 **统一追溯 Jenkins / GitLab CI / Gitea Actions / GitHub Actions / 自定义 CI**  
> ✅ 不只是展示流水线状态，更要展示构建物由哪次流程、哪个提交所产生。

- **构建物与 CI 可追溯**：记录由哪次 CI 流程和构建执行产生了构建物。
- **构建物与 Git 可追溯**：关联构建所使用的 Git 仓库和源码提交。
- **构建物与制品库关联**：将构建结果关联到 OCI/Harbor 镜像仓库及 Tag 或 Digest。
- **构建物与部署连续追溯**：配合 Devops-CD，在统一的链路中查看部署来源。
- **支持单套或多套 CI**：可以只接入 Jenkins、GitLab CI、Gitea Actions、GitHub Actions 或自定义 CI；支持多套 CI 只是扩大覆盖范围。
- **支持多 Git 平台**：接入 GitLab、GitHub、Gitee、Gitea，以及自定义 Git 平台。
- **非侵入式集成**：通过 API 和映射接入，无需重写现有 CI 配置。
- **统一审计视图**：聚合构建记录、日志、权限操作、制品信息和部署信息。
- **适合小团队**：Docker Compose 快速部署，架构轻量，也可接入 OIDC/SSO 和 LDAP。

### 核心追溯链路

```mermaid
flowchart LR
    classDef blue fill:#4A72FA,stroke:none,color:#fff,rx:15,ry:15,font-weight:bold;
    classDef orange fill:#FF7A00,stroke:none,color:#fff,rx:15,ry:15,font-weight:bold;
    classDef green fill:#12B76A,stroke:none,color:#fff,rx:15,ry:15,font-weight:bold;
    classDef purple fill:#7857F7,stroke:none,color:#fff,rx:15,ry:15,font-weight:bold;
    classDef red fill:#F94B52,stroke:none,color:#fff,rx:15,ry:15,font-weight:bold;
    classDef cyan fill:#00BDB5,stroke:none,color:#fff,rx:15,ry:15,font-weight:bold;
    classDef gray fill:#475467,stroke:none,color:#fff,rx:15,ry:15,font-weight:bold;

    A["Git Commit"]:::blue
    B["3rd Party Scan<br><span style='font-size:10px; font-weight:normal;'>Commit Status Write-back</span>"]:::orange
    C["Builder"]:::green
    D["Image<br>Registry"]:::purple
    E["Trivy Scan<br><span style='font-size:10px; font-weight:normal;'>Ayc Scan Write-back</span>"]:::red
    F["Deploy"]:::cyan
    G["Notification<br><span style='font-size:10px; font-weight:normal;'>Webhook / Bot</span>"]:::gray

    A --> B --> C --> D --> E --> F --> G
```

## 系统界面

![系统概览](docs/Image/system_info_zh.png)

![运行状态](docs/Image/system_running_zh.png)

## 架构全景图

![系统架构图](docs/Image/devops-glue-arch.png)

## 快速开始
<details>
<summary>点击展开</summary>

```bash
# 1. 克隆
git clone https://github.com/jeanslw/Devops-Glue.git
cd Devops-Glue

# 2. 安装依赖
composer install

# 3. 配置环境
cp config/app.env.example config/app.env

# 3.1 Docker 或 Podman 部署需复制根目录 .env，编辑 .env 填写 DB_USER / DB_PASS / DB_ROOT_PASS（以及 CD 相关项）；
cp .env.example .env

# 4. 启动（PHP 内置服务器或 Docker/Podman）
php -S 0.0.0.0:8080 -t public/
# 或
docker compose up -d --build
# 或：Podman 4.7.0+，并以 Docker Compose v2.2.0+ 作为外部 provider
podman compose up -d --build

# 5. 验证
curl http://localhost:8080/healthz
```

Podman 部署请用 `podman compose version` 核对 provider。正式版 `podman-compose` v1.6.0 不支持本仓库依赖 `env-check` 成功退出的 fail-closed 启动方式。WSL 应选择 Linux 内的 provider 路径，不要指向会生成 `D:\...` 挂载路径的 Windows 可执行文件。详见[管理员配置手册](docs/管理员配置手册.md#6-启动服务)。

访问 `http://localhost:8080/admin` 进入管理面板（账号密码见 `config/app.env`）。

访问 `http://localhost:8080/api/docs` 查看交互式 API 文档（Swagger UI）。
</details>

## 运行环境

| 组件 | 版本要求 | 部署 |
|---|---|---|
| 语言 | PHP 8.1+ | — |
| 项目管理 | Composer v2.9.4 | — |
| 数据库 | SQLite / MySQL 8.0+ / MariaDB 10.4+ | 自建或 SaaS |
| Jenkins | v2.60+ | 自建 |
| GitLab | v9.0+（API v4） | 自建 |
| Gitea | 1.x 系列（API v1） | 自建 |
| GitHub | API v3 | SaaS |
| Gitee | API v5 | SaaS |
| Harbor | v1.10.1 / v2.x | 自建 |
| Registry（OCI Distribution） | registry:2 |自建|

## 文档

| 文档 | 语言 | 说明 |
|------|------|------|
| [API_文档](docs/API_参考.md) | 中文 | API 接口、请求/响应格式、快速测试 |
| [架构全景图](docs/架构全景图.md) | 中文 | 整体数据流、组件关系、部署模式矩阵|
| [管理员手册](docs/管理员配置手册.md) | 中文 | 环境变量、映射配置、自定义 Git 平台 |
| [用户配置手册](docs/用户配置手册.md) | 中文 | 用户使用配置手册 |
| [单点登录](docs/单点登录.md) | 中文 | Jenkins / Harbor / GitLab 用 Glue 账号单点登录（OAuth2 / OIDC） |
| [技术文档](docs/技术文档.md) | 中文 | 架构设计、数据库设计、数据流程、故障排查（中文） |
| [对接服务版本兼容性说明](docs/对接服务版本兼容性说明.md) | 中文 | Jenkins / GitLab / Gitea / Harbor / Registry 版本支持情况与边界 |
| [常见问题](docs/常见问题.md) | 中文 | 常见问题与排查指南（中文） |
| [更新日志](docs/更新日志.md) | 中文 | 版本发布记录 |
| [贡献指南](CONTRIBUTING_ZH-CN.md) | 中文 | 中英文档编写 / 翻译 / 同步维护规范 |

## 相关项目

> 🔗 **这是一个 CI 增强组件** |获得完整系统需要 CD 部署服务 → [Devops_CD](https://gitee.com/jeanslw/devops_cd)

## 许可证

MIT

## 联系方式

- 问题与 PR：[Issues](https://gitee.com/jeanslw/Devops_Glue/issues)
- 邮箱：jeanslw@qq.com
