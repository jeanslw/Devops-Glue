# Devops-Glue API
Devops-Glue is an integration and traceability API for existing toolchains. Based on Slim4, it is a lightweight CI management service built for small teams, a continuous integration/continuous delivery data aggregation platform designed specifically for small teams.

> **[Chinese](README_ZH-CN.md) | [English](README.md)**

[![Releases](https://img.shields.io/github/v/release/jeanslw/Devops-Glue?style=flat-square&label=Release)](https://github.com/jeanslw/Devops-Glue/releases/latest)
[![CI Pipeline](https://github.com/jeanslw/Devops-Glue/actions/workflows/ci.yml/badge.svg)](https://github.com/jeanslw/Devops-Glue/actions/workflows/ci.yml)
[![Security Check](https://github.com/jeanslw/Devops-Glue/actions/workflows/security.yml/badge.svg)](https://github.com/jeanslw/Devops-Glue/actions/workflows/security.yml)
[![Last Commit](https://img.shields.io/github/last-commit/jeanslw/Devops-Glue?style=flat-square&label=Last%20Commit)](https://github.com/jeanslw/Devops-Glue/commits/main/)
[![Docker Tag](https://img.shields.io/docker/v/jeanslw/devops-glue/latest?label=version&logo=docker)](https://hub.docker.com/r/jeanslw/devops-glue)
[![Docker Pulls](https://img.shields.io/docker/pulls/jeanslw/devops-glue)](https://hub.docker.com/r/jeanslw/devops-glue)
[![Paired](https://img.shields.io/badge/Paired-Devops__CD-green?logo=python)](https://github.com/jeanslw/Devops_CD)

## Why Choose Devops-Glue + CD?

> 🔗 **Artifact traceability comes first**: associate build artifacts with CI workflows and Git source code, then extend the same chain to image registries and deployments.  
> 🔧 **Unified traceability for Jenkins / GitLab CI / Gitea Actions / GitHub Actions / Custom CI**  
> ✅ It does more than display pipeline status—it display how a build artifact was produced and which source commit it came from.  

- **Artifact-to-CI traceability**: record which CI workflow and build execution produced an artifact.
- **Artifact-to-Git traceability**: associate a build with its Git repository and source commit.
- **Artifact-to-registry association**: connect build results with OCI/Harbor repositories and image tags or digests.
- **Continuous artifact-to-deployment traceability**: use Devops-CD to follow the same chain through deployment.
- **Support for one or multiple CI systems**: integrate Jenkins, GitLab CI, Gitea Actions, GitHub Actions, or custom CI independently. Multiple-CI support primarily expands compatibility and coverage.
- **Support for multiple Git platforms**: integrate GitLab, GitHub, Gitee, Gitea, and custom Git platforms.
- **Non-invasive integration**: connect through APIs and mappings without rewriting existing CI configurations.
- **Unified audit view**: aggregate build records, logs, permissions, artifact information, and deployment information.
- **Small-team friendly**: Docker Compose deployment, a lightweight architecture, and optional OIDC/SSO and LDAP integration.

### Core Traceability Chain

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
 
## System Screenshots

![System Overview](docs/Image/system_info.png)

![System Status](docs/Image/system_running.png)

##  Architecture Overview

![System Architecture](public/assets/devops-glue-arch.svg)

## Quick Start
<details>
<summary>Click to expand</summary>

```bash
# 1. Clone
git clone https://github.com/jeanslw/Devops-Glue.git
cd Devops-Glue

# 2. Install dependencies
composer install

# 3. Configure environment
cp config/app.env.example config/app.env

# 3.1 For Docker or Podman deployment, copy the .env file from the root directory and edit it to fill in DB_USER / DB_PASS / DB_ROOT_PASS (as well as CD-related items);
cp .env.example .env

# 4. Start (PHP built-in server or Docker/Podman)
php -S 0.0.0.0:8080 -t public/
# OR
docker compose up -d --build
# OR: Podman 4.7.0+ with Docker Compose v2.2.0+ as the external provider
podman compose up -d --build

# 5. Verify
curl http://localhost:8080/healthz
```

For Podman, verify the provider with `podman compose version`. Stable `podman-compose` v1.6.0 is not supported for the shipped fail-closed `env-check` dependency. On WSL, select the Linux provider path rather than a Windows binary that produces `D:\...` mounts. See [Admin Manual](docs/ADMIN_MANUAL.md#6-start-the-service).

Visit `http://localhost:8080/admin` for the admin panel (credentials in `config/app.env`).

Visit `http://localhost:8080/api/docs` for interactive API docs (Swagger UI).
</details>

## Requirements

| Component | Version | Deployment |
|---|---|---|
| Language | PHP 8.1+ | — |
| Package Manager | Composer v2.9.4 | — |
| Database | SQLite / MySQL 8.0+ / MariaDB 10.4+ | Self-hosted or SaaS |
| Jenkins | v2.60+ | Self-hosted |
| GitLab | v9.0+ (API v4) | Self-hosted |
| Gitea | 1.x series (API v1) | Self-hosted |
| GitHub | API v3 | SaaS |
| Gitee | API v5 | SaaS |
| Harbor | v1.10.1 / v2.x | Self-hosted |
| Registry (OCI Distribution) | registry:2 | Self-hosted|

## Documentation

| Document | Language | Description |
|----------|----------|-------------|
| [API Reference](docs/API_Reference.md) | EN | API endpoints, request/response formats, quick tests |
| [ARCHITECTURE](docs/ARCHITECTURE.md) | EN | Overall data flow, component relationships, deployment pattern matrix|
| [Admin Manual](docs/ADMIN_MANUAL.md) | EN | Environment variables, mapping config, custom Git platform |
| [User Manual](docs/USER_MANUAL.md) | EN | User Guide|
| [Single Sign-On](docs/Single-Sign-On.md) | EN | OAuth2 / OIDC SSO for Jenkins / Harbor / GitLab |
| [Technical Guide](docs/Technical-Guide.md) | EN | Architecture, DB design, data flows, troubleshooting |
| [Integrated Service Version Compatibility](docs/Integrated-Service-Version-Compatibility.md) | EN | Jenkins / GitLab / Gitea / Harbor / Registry version support and boundaries |
| [FAQ](docs/FAQ.md) | EN | Common issues and troubleshooting |
| [Changelog](docs/CHANGELOG.md) | — | Release notes |
| [Contributing Guide](CONTRIBUTING.md) | EN | How to write / translate / keep EN & CN docs in sync |

## Related Projects

> 🔗 **This is a CI enhancement component** | The full system requires the CD deployment service → [Devops_CD](https://github.com/jeanslw/Devops_CD)

## License

MIT

## Contact

- Issues & PRs: [Issues](https://github.com/jeanslw/Devops-Glue/issues)
- Email: jeanslw@gmail.com
