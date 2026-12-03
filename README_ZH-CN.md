# Devops-Glue API
Devops-Glue API 是基于 Slim4 为小团队打造的 DevOps 工具链增强集成平台。支持统一视图、RBAC、API，主流多Git平台，支持任何CI。

<p align="center">
  <strong>🔧 轻量级 CI 管理服务 | 专为小团队设计的持续集成/持续交付数据聚合平台</strong><br/>
</p>

[![Releases](https://img.shields.io/github/v/release/jeanslw/Devops-Glue?style=flat-square&label=Release)](https://github.com/jeanslw/Devops-Glue/releases/latest)
[![CI Pipeline](https://github.com/jeanslw/Devops-Glue/actions/workflows/ci.yml/badge.svg)](https://github.com/jeanslw/Devops-Glue/actions/workflows/ci.yml)
[![Security Check](https://github.com/jeanslw/Devops-Glue/actions/workflows/security.yml/badge.svg)](https://github.com/jeanslw/Devops-Glue/actions/workflows/security.yml)
[![Last Commit](https://img.shields.io/github/last-commit/jeanslw/Devops-Glue?style=flat-square&label=Last%20Commit)](https://github.com/jeanslw/Devops-Glue/commits/main/)
[![Docker Tag](https://img.shields.io/docker/v/jeanslw/devops-glue/latest?label=version&logo=docker)](https://hub.docker.com/r/jeanslw/devops-glue)
[![Docker Pulls](https://img.shields.io/docker/pulls/jeanslw/devops-glue)](https://hub.docker.com/r/jeanslw/devops-glue)
[![Paired](https://img.shields.io/badge/Paired-Devops__CD-green?logo=python)](https://gitee.com/jeanslw/devops_cd)

> 🔗 **本项目为CI增强组件** | 完整系统需配套 CD 部署服务 → [Devops_CD](https://gitee.com/jeanslw/devops_cd)

## 为什么选择 Devops-Glue + CD？

> 🔧 **给 Jenkins / GitLab CI / Gitea CI / Custom CI 统一管理控制台**
> ✅ **分散不同的CI系统**： Jenkins 、 GitLab CI 、Gitea CI 和自定义CI变得可管理、可视化、可审计

- 🔍 **统一构建视图**：跨引擎聚合检索所有构建历史，告别多平台切换
- 📝 **统一日志中心**：包含操作日志、API调用日志、部署日志
- 🔧 **支持LDAP/SSO登录**：轻松融入企业内部管理体系，彻底告别信息孤岛，实现账户互通。
- 📝 **Custom_Push**：新增的Custom_Push功能，正交设计让拉取式、推送式同时兼得 [\[**应用案例**\]](docs/管理员配置手册.md#12-配置构建模式)
- 🚀 **支持横向扩展**：nginx/web/mysql独立容器，默认支持横向扩展的架构设计
- 🔐 **细粒度 RBAC**：比原生插件更灵活的权限管控，精准匹配中小团队组织架构
- 🚀 **非侵入式接入**：仅通过 API 对接，零修改现有 CI 配置，10分钟完成纳管

> **[英文版](README.md)**

![系统概览](docs/Image/system_info_zh.png)
![运行状态](docs/Image/system_running_zh.png)

## 功能特性

- **自定义推送式 CI（Custom_Push）** — 用户 CI 推送 →  Devops-Glue 模式，仅存元数据，与 pull-based CI 正交可同时启用。
- **多构建通道** — Jenkins + GitLab CI + Gitea CI + Custom_Push，随意切换或并存。
- **统一日志** — 日志中心包括：操作日志、API调用日志、CD部署日志功能，供安全审计，日志审计。
- **构建记录** - 拉取式构建记录、推送式构建记录，统一构建日志，一目了然，不再到处查看日志。
- **多平台 Git** — GitLab · GitHub · Gitee · Gitea，企业内部自建 或 SaaS 均可。
- **全链路映射** — Job/Pipeline/Actions ID ↔ Git 仓库 ↔ Harbor 镜像Tag ↔ CD 部署，代码→构建→产物自动关联,配合CD服务，构成完整链路。
- **安全扫描审计** — SAST、密钥扫描、依赖漏洞检测，通过 Commit Status 回写。
- **角色权限（RBAC）** — 多级自定义角色，权限按角色可配置。内置系统角色，其余角色及其权限由管理员在后台创建，权限键与隐含规则全部存数据库。
- **统一API** — 提供安全token，token 撤销、删除，细粒度scope管控，供CD 服务等第三方安全调用。
- **管理面板** — 服务监控/映射配置/安全扫描/用户管理/构建模式/构建记录/日志中心/API管理/系统设置。
- **权威构建产物** — 正常构建流程通过scan-sync回写获取，失效记录自动安全清理，偶遇回写失败还可通过日志推导回填，所有构建产物都必须经过镜像仓库验证。
- **零配置启动** — 默认 SQLite，一键切换 MySQL / MariaDB (推荐)。
- **国际化** — 中/英文双语界面，`?lang=` 即时切换，基于 `symfony/translation`。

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
| Gitea | v1.27.x（API v1） | 自建 |
| GitHub | API v3 | SaaS |
| Gitee | API v5 | SaaS |
| Harbor | v1.10.1 / v2.x | 自建 |
| Registry（OCI Distribution） | registry:2 |自建|

> **Harbor 机器人账户：** 通过机器人账户调用 REST API 需 Harbor **v2.2.0+**（secret 制）。v1.x / v2.0.x / v2.1.x 的机器人令牌为 JWT（仅 Docker/Helm CLI），请改用普通账户。详见 [docs/管理员配置手册.md](docs/管理员配置手册.md#11-接入-harbor)。

完整环境变量参考和 CORS 配置请见 [docs/管理员配置手册.md](docs/管理员配置手册.md)。

## 文档

| 文档 | 语言 | 说明 |
|------|------|------|
| [API_文档](docs/API_参考.md) | 中文 | API 接口、请求/响应格式、快速测试 |
| [架构全景图](docs/架构全景图.md) | 中文 | 整体数据流、组件关系、部署模式矩阵|
| [管理员手册](docs/管理员配置手册.md) | 中文 | 环境变量、映射配置、自定义 Git 平台 |
| [用户配置手册](docs/用户配置手册.md) | 中文 | 用户使用配置手册 |
| [单点登录](docs/单点登录.md) | 中文 | Jenkins / Harbor / GitLab 用 Glue 账号单点登录（OAuth2 / OIDC） |
| [技术文档](docs/技术文档.md) | 中文 | 架构设计、数据库设计、数据流程、故障排查（中文） |
| [对接服务版本兼容性说明](docs/对接服务版本兼容性说明.md) | 中文 | Jenkins / GitLab / Gitea / Harbor 版本支持情况与边界 |
| [常见问题](docs/常见问题.md) | 中文 | 常见问题与排查指南（中文） |
| [更新日志](docs/更新日志.md) | 中文 | 版本发布记录 |
| [贡献指南](CONTRIBUTING_ZH-CN.md) | 中文 | 中英文档编写 / 翻译 / 同步维护规范 |

## 相关项目

- **Devops-CD** — 持续部署系统，依赖于本系统。
  https://gitee.com/jeanslw/devops_cd

## 许可证

MIT

## 联系方式

- 问题与 PR：[GitHub Issues](https://github.com/jeanslw/Devops-Glue/issues)
- 邮箱：jeanslw@qq.com
