# Devops-Glue Architecture Overview

## System Architecture

![System Architecture](Image/devops-glue-arch.png)

> **Security-scan write-back** (since v2.11.6): a CI scan step calls `POST /api/build/{path}/commit-status`, which only enqueues a job and returns 202. A resident worker in the worker container consumes the queue and calls the Git Provider `setCommitStatus` to publish the status badge. This endpoint does not write `ci_pipeline_artifacts` — image tags are written by `/scan-sync`, `/registry-sync` and `/report` (audit rows are written by the worker after calling the Git API).

## Component Relationships
```
┌────────────────────────────────────────────────────────────┐
│     Shared/Independent Database (SQLite/MySQL/MariaDB)     │
│                                                            │
│  ci_*             ← CI read/write                          │
│  cd_*             ← CD read/write                          │
└────────────────────────────┬───────────────────────────────┘
			                 │
		              ┌──────┴──────┐
		              ↓             ↓
			   ┌─────────────┐ ┌─────────┐
			   │ Devops-Glue │ │Devops-CD│
			   │    :8080    │ │  :8081  │
			   └─────────────┘ └─────────┘
```

> **Database Selection**: Devops-Glue and CD Service are recommended to share one database instance, but it is not required — the two sides integrate over HTTP APIs and their `ci_*` / `cd_*` tables never conflict, so separate databases (or different drivers) also work.
> - **SQLite**: Zero-configuration, suitable for single-host development/testing. For container deployments, mount `./data/db` as a shared volume (container `/data/db`) so both processes can access the same `.db` file.
> - **MySQL 8.0+ / MariaDB 10.4+**: Recommended for production. Supports concurrent reads and writes, no shared volume required.

## Controller Modules

`src/Controller/` is split by functional domain. The original `AdminController` (a single god class carrying all admin capabilities) is now split into 13 controllers under the `Admin\` namespace, sharing the `BaseAdminController` base (operation logging / client IP / topology-cache invalidation / super-admin check) while each depending only on the services its domain needs:

| Controller | Responsibility |
|---|---|
| `MainController` | Health check / mapping list / platform discovery |
| `Build/*` | Build trigger / pipeline / scan / commit-status / registry sync |
| `GitController` | Branch query |
| `HarborController` | Harbor registry query / scan |
| `RegistryController` | Generic registry listing (Harbor / registry:2) |
| `Admin\AuthController` | Login / logout / change password / login locks / my permissions |
| `Admin\UserController` | User CRUD / status / change password |
| `Admin\RoleController` | Role CRUD |
| `Admin\PermissionController` | Permission register / delete / implied rules |
| `Admin\ApiTokenController` | API token management |
| `Admin\ConfigController` | Build mode / platform-level config |
| `Admin\ConnectionController` | Platform connection config |
| `Admin\OidcController` | OIDC config |
| `Admin\VersionController` | Platform API version management |
| `Admin\MappingController` | CI/image mapping & auto discovery |
| `Admin\LogController` | Audit & build logs |
| `Admin\SystemController` | System info / migrate / backup / tag jobs |
| `Admin\WritebackQueueController` | Async write-back queue monitoring / dead-letter retry |

## Deployment Topology (Container Split)

The CI web layer is **stateless** — token auth (no `$_SESSION`), all state in the shared DB — so it can scale out horizontally. The only single-instance part is the scheduled timer jobs, moved into a dedicated worker container. Containers are split three ways:

| Service | Image | Runs | Port | Replicas |
|---|---|---|---|---|
| `nginx` | `nginx:1.28-alpine` (official) | Edge: serves static files, fastcgi-forwards PHP to `web` | 80 → host 8080 | 1 |
| `web` | `devops-glue:latest` | pure php-fpm (no nginx / supervisor) | 9000 (FastCGI, internal) | 1..N (stateless) |
| `worker` | `devops-glue:latest` | supervisord → 5 resident loops | — | 1 |

- **`nginx`** is the only HTTP entry point. `./public` is bind-mounted read-only onto `/app/public` for static serving; every `.php` request is `fastcgi_pass` to the `glue_php` upstream (`web:9000`).
- **`web`** runs the image's default `CMD` (`php-fpm -F`) with no container_name/ports, so `docker compose up -d --scale web=N` scales it horizontally; after scaling, restart `nginx` to re-resolve the upstream through container DNS.
- **`worker`** overrides the command to `supervisord -n -c /etc/supervisor/conf.d/supervisord.conf`, running the five resident loops below.

### Worker scheduled jobs

| program | CLI | Interval env (default) |
|---|---|---|
| `tag-cleanup` | `cli/cleanup-pipeline-tags.php` | `TAG_CLEANUP_INTERVAL` (3600s) |
| `tag-backfill` | `cli/backfill-pipeline-tags.php` | `TAG_BACKFILL_INTERVAL` (1800s) |
| `api-log-cleanup` | `cli/cleanup-api-access-logs.php` | `API_ACCESS_LOG_CLEANUP_INTERVAL` (86400s) |
| `db-backup` | `cli/backup-db.php` | `DB_BACKUP_INTERVAL` (86400s) |
| `writeback-worker` | `cli/writeback-worker.php` | `CI_WRITEBACK_INTERVAL` (10s) |

### Distributed job lock

To guarantee at-most-one timer run even if several worker replicas are started, the CLIs take a **lease lock in `ci_cache`** (`Database::tryAcquireLock` / `releaseLock`) before doing work:

- Key is `cache_key = 'lock:<name>'`, shared across instances (MySQL multi-instance, or a shared SQLite file).
- Acquisition deletes expired leases, then `INSERT`s its own — a PK conflict means another instance holds a valid lease → exit 0 ("skip").
- The lease auto-expires after its TTL, so a crashed holder can't deadlock the schedule; release is token-scoped so a timeout-takeover can't delete the new holder's lock.

```
                 nginx  × 1  (edge: static + fastcgi)  ──────┐
                                                             ▼
                 web  × N  (php-fpm, stateless)   ← scale out
                          │
                          ▼   shared DB (MySQL / SQLite)
                 worker  × 1  (5 resident loops, DB lease lock)
```

> **SQLite**: still a single file — mount one shared `data/db` volume; the lock serializes via the same file's WAL busy-timeout. For true multi-instance concurrency, use MySQL.

### Bare-metal Deployment

Without Docker/supervisord, deployment has two parts:

- **Web layer**: regular nginx + php-fpm (stateless, horizontally scalable). Point `nginx` `root` at the project's `public/` (the single entry point `index.php`), `try_files`-rewrite to `index.php` for Slim routing, and fastcgi-forward PHP requests to php-fpm. The repo's `config/docker/nginx.conf` is a ready-made template — just replace the container path `/app` with your deploy path.
- **Timer jobs**: in containers the worker's supervisord sleep-loop drives them; on bare metal, schedule these CLIs from system cron (or systemd timers):

```cron
# hourly: clean up stale tags (matches TAG_CLEANUP_INTERVAL, default 3600s)
0 * * * * www-data php /opt/devops-glue/cli/cleanup-pipeline-tags.php >> /var/log/devops-glue/tag-cleanup.log 2>&1
# every 30 min: backfill log-derived tags (matches TAG_BACKFILL_INTERVAL, default 1800s)
*/30 * * * * www-data php /opt/devops-glue/cli/backfill-pipeline-tags.php >> /var/log/devops-glue/tag-backfill.log 2>&1
# daily: clean up expired API access and operation logs (API_ACCESS_LOG_CLEANUP_INTERVAL, default 86400s)
0 1 * * * www-data php /opt/devops-glue/cli/cleanup-api-access-logs.php >> /var/log/devops-glue/api-log-cleanup.log 2>&1
# daily: back up databases (DB_BACKUP_INTERVAL, default 86400s; requires DB_BACKUP_ENABLED)
0 2 * * * www-data php /opt/devops-glue/cli/backup-db.php >> /var/log/devops-glue/db-backup.log 2>&1
# async Git commit status write-back (CI_WRITEBACK_INTERVAL, default 10s; resident loop)
* * * * * www-data php /opt/devops-glue/cli/writeback-worker.php >> /var/log/devops-glue/writeback-worker.log 2>&1
```

Notes:

- **Switches default off**: tag cleanup and backfill are gated by `stale_tag_cleanup_enabled` / `backfill_tag_enabled` (default off); enable them on the **System Configuration → System Setup** page first, otherwise the CLI prints "skip" and exits 0. API log cleanup, DB backup and async write-back have their own switches.
- **Run user**: use the same user as the web process (php-fpm, e.g. `www-data`); otherwise root running first creates a root-owned SQLite file and the web side fails to write.
- **env loading**: the CLI auto-loads `config/app.env` via `cli/bootstrap.php` (paths relative to `__DIR__`, no cwd dependence), so no `cd` is needed in crontab.
- **Distributed lock safety**: the CLI has a built-in `ci_cache`-table lease lock, so even misconfigured duplicate crons (or mixing with a container worker) run at most one instance at a time; losing the lock just exits 0.
- **Log dir**: the redirected log directory must be writable by the run user.

## CI Build Modes: Pull-based vs Push-based

Devops-Glue supports two orthogonal CI modes that can be enabled simultaneously:

### Pull-based CI (Traditional)

- **Switch**: `build_mode` — enabled CI source set (`jenkins` / `gitlab_ci` / `gitea_ci` / `github_actions`, multi-select)
- **Direction**: Devops-Glue actively calls CI APIs to trigger builds, poll status, and fetch image tags
- **Providers**: `JenkinsBuildProvider`, `GitlabCiBuildProvider`, `GiteaCiBuildProvider`, `GithubActionsBuildProvider`
- **Flow**: Devops-Glue → CI API → Build → image registry → `scan-sync` (Harbor, with scan report) or `registry-sync` (any registry, no scan) → `ci_pipeline_artifacts`.

### Push-based CI (Custom_Push)

- **Switch**: `custom_push_enabled` (independent boolean, orthogonal to `build_mode`)
- **Direction**: User's own CI scripts push build status, log URL, and image tags to Devops-Glue
- **Provider**: `CustomPushBuildProvider` (implements `BuildProviderInterface`)
- **Flow**: User CI → Devops-Glue API → `ci_custom_builds` (metadata) + `ci_pipeline_artifacts` (image tags)

### Orthogonal Design

`build_mode` and `custom_push_enabled` are independent and can be combined freely:

| build_mode (enabled CI sources) | custom_push_enabled | Effect |
|---|---|---|
| jenkins | false | Jenkins pull-based only |
| gitlab_ci | false | GitLab CI pull-based only |
| gitea_ci | false | Gitea Actions pull-based only |
| github_actions | false | GitHub Actions pull-based only |
| jenkins,gitlab_ci,gitea_ci,github_actions | false | All four pull-based CIs |
| jenkins | true | Jenkins + Custom_Push simultaneously |
| gitlab_ci,gitea_ci,github_actions | true | GitLab CI + Gitea Actions + GitHub Actions + Custom_Push simultaneously |

### Custom_Push Key Design

- **Metadata only**: Devops-Glue stores build metadata in `ci_custom_builds`; image facts are canonicalized in `ci_pipeline_artifacts`.
- **Log proxy**: `log_url` is a pointer only; Devops-Glue proxies log content and **does not store logs**. Since Devops-Glue cannot verify build authenticity, logs as evidence must be held by the executor (user CI)
- **API endpoints**:
  - `POST /api/build/{path}/report` — report terminal build result and image tag in one call
- **Config-driven**: `CustomPushBuildProvider` is registered via the `build.custom_providers` array in `settings.php`, ready out of the box
- **Auto-discovery**: When `custom_push` is enabled, auto-discovery scans Git platforms for projects configured with custom_push
- **pipeline_iid constraint**: To align with `ci_pipeline_artifacts` constraints, `pipeline_iid` must be an integer; duplicate reports overwrite (UPDATE) the existing record

## Deployment Mode Matrix

| Deployment Type | Mode | Implementation |
|-----------------|------|----------------|
| SSH (single host) | Custom Command | Shell script with `{image}` `{tag}` `{project}` placeholders |
| SSH (single host) | Ansible Playbook | `ansible-playbook -e image={image} -e tag={tag}` |
| Docker Compose | Remote YAML | `cd {path} && docker compose up -d` |
| Docker Compose | Inline YAML | SFTP upload compose YAML → auto-create dir → startup |
| K8s kubectl | SSH apply | SSH to master → `kubectl apply -f` |
| K8s Helm | SSH kubectl | `helm upgrade --install` + version verification |
| K8s Argo CD | REST API | PATCH image → sync → poll until Healthy |
| K8s Flux CD | SSH kubectl | PATCH resource → wait for ready |

## Design Patterns

- **Strategy Pattern**: `BuildProviderInterface` (Devops-Glue) / `Deployer` (Python CD) abstract base class + Registry
- **Factory Pattern**: `GitProviderFactory` auto-matches Git platform adapter by URL
- **Dual-driver Database**: SQLite / MySQL / MariaDB unified interface, one codebase for three modes, optionally sharing a database instance with CD Service
- **Orthogonal CI Design**: `build_mode` (pull-based) and `custom_push_enabled` (push-based) are independent switches that can be combined freely and enabled simultaneously

## Problem Statement

Fragmented DevOps toolchain for SMBs:

- Git platforms (GitLab/Gitee/GitHub/Gitea) → Unified integration
- CI engines (Jenkins/GitLab CI pull-based + Custom_Push push-based, theoretically supporting all CI) → Unified integration
- Image registry (Harbor / registry:2) → Scan & registry sync
- Deploy targets (SSH/Docker/K8s) → Unified execution
- Notifications (DingTalk/WeCom) → Auto-push

**One sentence: glue scattered DevOps tools into a single layer.**