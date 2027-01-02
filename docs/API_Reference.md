# Devops-Glue API Reference

> *Version:v2.11.8 Last updated: 2026-12-04*

Base URL: `http://your-domain.com/api`

All endpoints support both `GET` and `POST` unless otherwise noted (`trigger` and scan endpoints are `POST` only).

---

## Response Formats

Use the `?format=` query parameter to control output:

| Parameter | Example | Content-Type |
|---|---|---|
| `?format=raw` (default) | `["java/registry","static"]` | `application/json` (raw array) |
| `?format=json` | `{"data":["java/registry","static"]}` | `application/json` |
| `?format=xml` | `<?xml...><root><item>java/registry</item></root>` | `application/xml` |

## Common Errors

```json
{
  "code": 400,
  "i18n_key": "api.upstream_error",
  "params": {"detail": "Error description"}
}
```

> By default only `i18n_key` and `params` are returned; the ~~plain-text `message`~~ compatibility field is included only when `API_ERROR_MESSAGE_COMPAT` is enabled.

| Status | Meaning |
|---|---|
| 200 | Success |
| 204 | CORS preflight success |
| 400 | Bad request |
| 401 | Unauthorized (missing or invalid token) |
| 403 | Forbidden (insufficient permissions) |
| 404 | Resource not found |
| 500 | Server error (Jenkins/Harbor unreachable, etc.) |
| 503 | Service unavailable (Harbor scanner disabled, etc.) |

## CORS

All endpoints allow cross-origin access by default (`Access-Control-Allow-Origin: *`).

Allowed methods: GET, POST, PUT, DELETE, PATCH, OPTIONS.
Allowed headers: Content-Type, Authorization, X-Requested-With, Accept.

To restrict origins, edit `config/settings.php`:

```php
'cors' => [
    'allowed_origins' => ['https://your-frontend.com'],
],
```

---

## Public Endpoints (No Auth)

| Endpoint | Method | Description |
|---|---|---|
| `/healthz` | GET | Liveness / readiness probe (no auth, DB only) |
| `/api/i18n/{locale}` | GET | Get language pack (`zh_CN` or `en`) |
| `/api/docs` | GET | Swagger UI page (shows the embedded login form when unauthenticated) |
| `/api/admin/login` | POST | Login, returns Bearer token |
| `/api/admin/logout` | POST | Logout, revoke token |
| `/admin` | GET | Admin panel page (HTML, not a JSON API) |
| `/oauth/authorize` | GET/POST | OAuth2 authorization code flow: consent page / submit authorization |
| `/oauth/token` | POST | Exchange authorization code for an access token |
| `/oauth/userinfo` | GET/POST | OAuth2 user info |
| `/oauth/userinfo/emails` | GET | GitHub-style emails sub-endpoint (for clients that fetch email via the GitHub emails flow) |
| `/.well-known/openid-configuration` | GET | OIDC discovery document (public; see [Single-Sign-On](Single-Sign-On.md)) |
| `/.well-known/jwks.json` | GET | OIDC signing keys (public) |

`GET /api/openapi.json` is **not public**: it accepts only `Authorization: Bearer <token>` and returns 401 without valid credentials. During first initialization only (empty `ADMIN_PASSWORD` and no admin user), it is accessible without credentials.

> **Note:** `GET /api/health` and `GET /api/health/static` **require a Bearer token** (see the "Health Check" section below) — they are not public endpoints.

---

## Liveness / Readiness Probe

```
GET /healthz
```

Unauthenticated external probe for Uptime Kuma / cloud load balancers / container orchestration. It only checks database reachability, the applied versions and schema alignment — it does not probe Jenkins/Git/Harbor and returns in milliseconds.

```json
{
  "status": "ok",
  "db": true,
  "app_version": "2.11.8",
  "schema_version": "2.11.8",
  "seed_version": "2.11.8",
  "schema_current": true,
  "schema_ahead": false,
  "auto_migrate": true,
  "time": 1760000000
}
```

- **HTTP 200 + `status=ok`**: the database is reachable and `schema_current` is `true`, or `null` (manual mode where the structural migration never ran = unknown: neither degraded nor falsely aligned).
- **HTTP 200 + `status=degraded`**: the database is reachable but the version is unaligned (`schema_current=false`) — either **the code was upgraded before the migration ran** (`schema_ahead=false`) or **the code was rolled back** (`schema_ahead=true`); when tables really are missing, `tables_missing` (the missing core tables) is emitted as well. **This does not return 503**: during a rolling upgrade ("new code + old schema") and during a rollback ("old code + new database") the unaligned state is expected; returning 503 as well would make the LB / K8s pull every replica. A table-list drift found by the in-code self-check (`tables_list_drift`) also only degrades, never pulls traffic — what is broken is the bookkeeping, not the data.
- **HTTP 503 + `status=degraded`**: not ready — the database connection failed (`db=false`), or it connected but the version table is missing (empty/uninitialized database, in which case `db=true`, so monitoring can tell it from a real outage).
- `schema_current`: **only `schema_version` is authoritative** (written exclusively by paths that actually ran DDL) compared against the current `APP_VERSION`; `null` when there is no `schema_version` (unknown, never treated as degraded). It deliberately does not fall back to `seed_version` — a refreshed seed says nothing about new business columns.
- `seed_version`: recorded only with `DB_AUTO_MIGRATE=false` (`null` in auto-migrate mode); it drives the seeding short-circuit and observation.
- `schema_ahead`: direction flag. `true` when `schema_version` is higher than `APP_VERSION` (the database is newer than the code = a likely **downgrade/rollback**); `false` when nothing is recorded. Combined with `schema_current=false` it distinguishes "the structural migration never ran" from "the code was rolled back".
- `tables_list_drift`: an **in-code bookkeeping self-check** (`Database::schemaListDrift()`, pure reflection, no database involved). It appears only when inconsistent and lists the tables that "the admin table list / this probe's `tables_missing` will fail to report". It never appears for correct code; when it does, this instance's `Database::schemaTables()` is out of sync with the `TABLE_*` constants in `AppConfig` (an upgrade or hand-patched build bypassed CI) — update to a build containing the fix. The same finding is written to the error log and called out in red on the admin "System Info → Table Consistency" row.
- Fix: after a code upgrade without migrating → run `php cli/migrate.php` or click the "Sync Schema" button on the "Data Management → 🗄️ Database" card, and `schema_current` returns to `true`; after a **rollback/downgrade** → follow the FAQ "Rollback / downgrade" entry first, then align the marker.

- `status`: `ok` (database reachable) | `degraded` (database unreachable)
- `db`: `true` / `false`
- `schema_version`: applied schema/seed version; `null` until first deployment marks it
- `time`: Unix timestamp (seconds)
- HTTP 200 (ok) / 503 (database unreachable — reported truthfully, not 500)

---

## Health Check

> **Auth:** `/api/health` requires a Bearer token (either an admin login token or any valid API token — no specific scope needed).

```
GET /api/health
```

Returns connectivity status of Jenkins, Git platforms, and Harbor, plus system stats.

```json
{
  "status": "ok",
  "checks": {
    "jenkins": true,
    "jenkins_version": "2.504",
    "git": [{"name": "gitlab", "api_version": "v4", "reachable": true}],
    "harbor": true,
    "harbor_version": "v2",
    "harbor_components": {"core": true, "jobservice": true, "registry": true}
  },
  "stats": {"total_maps": 15, "active_maps": 12, "git_platforms": 2, "harbor_repos": 8},
  "build_mode": "jenkins,gitlab_ci,gitea_ci,github_actions",
  "build_modes": ["jenkins", "gitlab_ci", "gitea_ci", "github_actions"],
  "build_mode_source": "database",
  "db_driver": "mysql",
  "app_version": "2.11.8",
  "app_env": "production",
  "time": "2026-08-10 12:00:00"
}
```

- `status`: `ok` | `degraded`
- `jenkins`: `true` / `false` / `null` (null = gitlab_ci mode, Jenkins not checked)
- `harbor`: `true` / `false` / `null` (null = registry URL not configured)
- `stats.harbor_repos`: number of distinct `registry_repository` values across active mappings (same for Harbor and registry:2)
- HTTP 200 (ok) / 503 (degraded)

> **Note:** for a `registry:2` connection (`registry_type=registry`), `checks.harbor` is a boolean reachability probe of `/v2/`, `harbor_version` is the probed distribution version (e.g. `2.0`, empty if undetectable), and `harbor_components` is `{"registry": true}` when reachable. A Harbor connection keeps the `core` / `jobservice` / `registry` component probe. Both types also return `registry_type` (configured type), `registry_detected_type` (actual type from the address: harbor/registry/unknown), and `registry_type_mismatch` (true when configured and actual differ — warning only, does not block).

### Static Health Info

```
GET /api/health/static
```

Does not probe external platforms (Jenkins / Git / Harbor). Returns stats + system info + Custom_Push state in milliseconds, so the front end can render non-probe cards first without being slowed down by external probes:

```json
{
  "status": "ok",
  "stats": {"total_maps": 15, "active_maps": 12, "git_platforms": 2, "harbor_repos": 8},
  "build_mode": "jenkins,gitlab_ci,gitea_ci,github_actions",
  "build_modes": ["jenkins", "gitlab_ci", "gitea_ci", "github_actions"],
  "build_mode_source": "database",
  "custom_push_enabled": true,
  "custom_push_providers": ["custom_push"],
  "db_driver": "mysql",
  "app_version": "2.11.8",
  "app_env": "production",
  "time": "2026-08-10 12:00:00"
}
```

> **Note:** `/api/health/static` accepts admin login tokens only; API tokens always get 403 (fail-closed).

---

## Main Module (`/api/main`)

> **Auth:** All Main endpoints require Bearer Token (obtained via `POST /api/admin/login`). Add `Authorization: Bearer <token>` header.

### List Jobs
```
GET /api/main/jobs/list
```

Returns string array: `["java/registry", "php/myapp", "static"]`

In `gitlab_ci` mode, returns active job names from mapping. In other modes, returns all Jenkins jobs (falls back to mapping on error).

### Job/Git/Harbor Mapping (grouped by project, 30s cache)
```
GET /api/main/map/list
```

Returns JSON with `projects` keyed by job name (or current_path), plus platform URLs:

```json
{
  "projects": {
    "tools/registry": {
      "git_platform": "gitlab",
      "build_provider": "jenkins",
      "git_remote": "http://URL/tools/registry.git",
      "project_id": 2,
      "web_url": "http://your-gitlab/group/project",
      "registry_repository": "mycode/code-runtime",
      "platform_source": "auto",
      "detection_method": "",
      "jobs": ["java/registry"]
    }
  },
  "jenkins_url": "http://your-jenkins:8080",
  "harbor_url": "http://your-harbor"
}
```

### Git Platforms (static config)
```
GET /api/main/git/platforms
```

Returns configured Git platforms and Harbor API info.

### Platform Discovery (dynamic scan)
```
GET /api/main/git/discovery
```

Returns configured and unconfigured Git platform list.

---

## Build Module (`/api/build`) — v2.3.0

> Unified entry for Jenkins / GitLab CI (pull-based) and Custom_Push (push-based, theoretically supporting all CI). Legacy `/api/jenkins/*` routes are deprecated.
>
> **Auth:** All Build endpoints require Bearer Token (obtained via `POST /api/admin/login`). Add `Authorization: Bearer <token>` header.

| Endpoint | Method | Description |
|---|---|---|
| `/api/build/jobs/list` | GET/POST | Build job list for CI admin page (raw: job name array; json: with provider info). CD deploy side uses `/api/build/projects` |
| `/api/build/projects` | GET/POST | Active mappings + latest tag per project (for CD deploy side; not filtered by build_mode) |
| `/api/build/config-mode` | GET | Build config mode (`{mode, source, has_jenkins, has_gitlab_ci}`) |
| `/api/build/{path}/trigger` | GET/POST | Trigger build (JSON body: `{"ref":"","variables":{"param":"value"}}`) |
| `/api/build/{path}/variables` | GET/POST | Build parameters / CI variables (raw: param name array; json: full metadata) |
| `/api/build/{path}/branches` | GET/POST | Git branch list (plain string array) |
| `/api/build/{path}/pipelines` | GET/POST | Pipeline list (`?list=id\|build\|time\|success`) |
| `/api/build/{path}/pipelines/{id}` | GET/POST | Pipeline detail + Jobs (each job has `id` + `log_url`) |
| `/api/build/{path}/pipelines/{id}/logs` | GET/POST | Pipeline logs (text/plain; `id`=run id, returns all job logs combined through the resolved provider) |
| `/api/build/{path}/pipelines/{id}/resolve-tag` | POST | Lazy fallback resolution of the image tag: for a successful pipeline that missed the harbor-scan writeback, walks job logs to extract the tag and caches it in the DB (body may carry `sha` to hit the cache, or `force=1` to force re-resolution and overwrite) |
| `/api/build/{path}/logs/{id}` | GET/POST | Build logs (text/plain; `id`=job id from `jobs[].id` of `/pipelines/{runId}`, not the run id) |
| `/api/build/{path}/pipelines/{id}/retry` | POST | Retry pipeline (GitLab CI / Gitea Actions / GitHub Actions; Jenkins and custom_push report unsupported) |
| `/api/build/{path}/pipelines/{id}/cancel` | POST | Cancel pipeline (GitLab CI / Gitea Actions / GitHub Actions; Jenkins and custom_push report unsupported) |
| `/api/build/{path}/scan-sync` | POST | Harbor scan sync (legacy Harbor entry; same write-back implementation as registry-sync, additionally reads the Harbor scan report. **ci_status required**: `success` / `failed` / `running`. `tag` optional = latest; `pipeline_iid` + `sha` must be supplied together, both omitted = fallback to latest pipeline. Artifact write gated on `ci_status=success` and complete pipeline identity; commit status writeback independent of CI outcome.) |
| `/api/build/{path}/registry-sync` | POST | Base write-back for any configured registry; does not read scan results (**ci_status required**: `success` / `failed` / `running`. `tag` optional = latest; `pipeline_iid` + `sha` must be supplied together, both omitted = fallback to latest pipeline. Works with Harbor and `registry:2`; artifact write gated on `ci_status=success` and complete pipeline identity. Response: `build_provider`, `sha` (`N/A` when unknown), `tag`, `registry_repository`, `vulnerability_count`, `scan_state` (`unknown`), `commit_status` `{success, message}`) |
| `/api/build/{path}/tag` | GET/POST | Pipeline -> Tag mapping (`?pipeline=10`) |
| `/api/build/{path}/tags` | GET/POST | Paginated project tag list (`?page=1&page_size=50`) |
| `/api/build/{path}/commit-status` | POST | Commit status write-back (security scans) |
| `/api/build/{path}/report` | POST | Custom Push CI result report (custom_push only, single terminal write) |

`{path}` is the job name or `current_path` from the job-git mapping.

### Trigger Build

POST JSON body (or GET query string as fallback for legacy Jenkins):
```json
{
  "ref": "master",
  "variables": {"param": "value"}
}
```
Body root-level keys (except `ref`, `variables`, `format`, `token`) are merged into variables automatically.

### Commit Status Write-back

Required: `sha`, `state` (`pending`/`success`/`failed`/`error`), `context`, `description`.
Optional: `target_url`, `check_type` (defaults to `context`), `tag`.

Works with all Git providers (GitLab/GitHub/Gitee/Gitea), independent of CI system.

**As of v2.11.6 this endpoint is asynchronous**: after validation it only enqueues a write-back job and immediately returns `202 Accepted` (`queued:true`, `job_id`); the Git commit status is **not yet visible when the response returns**. A background worker submits it and writes the `ci_security_checks` audit; failures are retried with backoff (max 5). Git providers overwrite by `(sha, context)`, so retries are idempotent. Eventual consistency is usually within seconds. Optionally pass `pipeline_iid` for per-build audit correlation.

### Scan Sync

`POST /api/build/{path}/scan-sync` is the legacy Harbor entry. In addition to the base write-back it reads the Harbor scan report and writes the result to the Git platform commit status (`harbor-scan` context). If `tag` is omitted, the first tag from the registry's tag list is used (for Harbor this is the most recently pushed).

Both write-back endpoints share one implementation (`RegistrySyncService`) and differ only in whether scan results are read. Scanning capability is supplied by the registry: Harbor supports it, `registry:2` does not — use `registry-sync` for a `registry:2` connection.

Request body: `ci_status` required (`success` / `failed` / `running`); `tag` optional (first tag from the registry's tag list when omitted); `sha` and `pipeline_iid` must be supplied together, both omitted falls back to the latest pipeline; `source_updated_at` optional.

### Registry Sync

`POST /api/build/{path}/registry-sync` performs the base write-back only: tag validation, `ci_pipeline_artifacts` write, the audit record and the Git commit status. It does not read vulnerability scan results, so it works with both Harbor and `registry:2`.

Request body: `ci_status` required (`success` / `failed` / `running`); `tag` optional (first tag from the registry's tag list when omitted — for `registry:2` the order is not defined, prefer supplying `tag`); `sha` and `pipeline_iid` must be supplied together, both omitted falls back to the latest pipeline; `source_updated_at` optional.

`ci_pipeline_artifacts` is written only when `ci_status=success` and the pipeline identity is complete (so a failed/running pipeline never produces a deployable artifact); the `ci_security_checks` audit record is written for every `ci_status` — `writeback_status=success` (push fact) / `skipped` (failed, running: audit only) — and the commit status is unaffected. The written digest follows the registry's current state: once the tag is confirmed to exist in the registry, its current digest is written — if the body carries a digest that differs from the registry's, the registry's wins; if absent, the registry's current digest is resolved. Response fields: `build_provider`, `sha` (`N/A` when unknown), `tag`, `registry_repository`, `vulnerability_count`, `scan_state` (`unknown` for this endpoint unless the caller uses `scan-sync`), and `commit_status` (`{success, message}`).

The audit record uses `check_type=registry-sync`; `scan-sync` uses `harbor-scan`. Readers accept both, so earlier records stay visible.

### Custom Push CI Result Report (report)

For custom_push build provider only: after user CI completes, report the terminal result in one call — no `pending`/`running` intermediate states. Devops-Glue only stores metadata and log URL pointers; it does not participate in builds nor store log content.

Required: `pipeline_iid` (build ID, integer), `status` (`success`/`failed`/`aborted`), `finished_at` (build completion time); when `status=success`, `tag` is required and `registry_repository` is resolved from `job_git_map` (body value ignored). `registry_repository` must be a path of at least two segments (e.g. `team/project/image`) and must not contain a scheme, host name or port; a value that does not match the format returns 400. On report, both the repository and the `tag` are verified to actually exist in the registry (400 if either is missing). The image digest is taken from the registry's current state: when `status=success` the body may carry `digest`/`image_digest`, which is compared with the registry's current digest — a mismatch is resolved in favor of the registry; if absent, the registry's current digest is resolved and written.
Optional: `started_at`, `ref`, `sha`, `exit_code`, `log_url`, `web_url`, `digest`/`image_digest` (image digest — recommended when `status=success`; falls back to the registry's current digest if absent).
Custom variables: any other field (e.g. `env`) is stored in `variables_json`.

```json
{
  "pipeline_iid": 123,
  "status": "success",
  "finished_at": "2026-08-18T10:05:12+08:00",
  "started_at": "2026-08-18T10:00:00+08:00",
  "sha": "a1b2c3d4e5f6",
  "ref": "main",
  "exit_code": 0,
  "log_url": "https://ci.example.com/build/123/log",
  "web_url": "https://ci.example.com/build/123",
  "tag": "v1.0.0",
  "env": "prod"
}
```

> On `success`, `tag` and a resolvable `registry_repository` are mandatory and `ci_pipeline_artifacts` is written (provider, project_id, pipeline_iid, project_key, repository, tag, status, digest); the digest follows the registry's current state, read by the CD layer via `GET /api/build/{path}/tag` (list views use `GET /api/build/projects` / `GET /api/build/{path}/tags`).
> Fields outside control fields (`pipeline_iid`/`status`/`finished_at`/`started_at`/`ref`/`sha`/`exit_code`/`log_url`/`web_url`/`tag`/`registry_repository`) are stored in `variables_json`.
> `(job_name, pipeline_iid)` is a unique key; duplicate reports overwrite (UPDATE) the existing record.

---

## Git Module (`/api/git`)

> **Auth:** All Git endpoints require Bearer Token (obtained via `POST /api/admin/login`). Add `Authorization: Bearer <token>` header.

```
GET /api/git/{path}/branches
GET /api/git/{path}/tags
GET /api/git/{path}/refs
```

`{path}` is the job name from the mapping (multi-segment names such as `group/sub/repo` are supported).

| Endpoint | Method | Returns |
|---|---|---|
| `/api/git/{path}/branches` | GET/POST | Array of branch names: `["master","devops","main"]` |
| `/api/git/{path}/tags` | GET/POST | Array of tag names: `["v1.0.0","v1.0.1"]` |
| `/api/git/{path}/refs` | GET/POST | `{"branches":[...],"tags":[...]}` (both in one call; recommended for CD's build-page ref dropdown) |

Supports GitLab, Gitee, GitHub, and Gitea. Automatically resolves the Git repository from the job mapping.

> - When `{path}` has no repository mapping, or the auto-detected platform is not registered, an empty array (`[]`) is returned; when the platform is unreachable the endpoint returns `404` + `git.query_failed` (a platform outage is never disguised as "this repository has no tags").
> - Requires the `git` scope. CD's service token is auto-issued by "Integrated Services → Enable" and includes it (since v2.9.0); credentials issued by v2.8.x are **healed automatically** during the upgrade bootstrap, so the service does not need to be re-enabled and the token does not need to be replaced.
> - `refs` is equivalent to calling `branches` and `tags` together, but resolves the job→repository mapping once, builds the platform client once, and both lists are guaranteed to come from the same repository snapshot. A failure on either side fails the whole call with 404.

---

## Harbor Module (`/api/harbor`)

> **Auth:** All Harbor endpoints require Bearer Token (obtained via `POST /api/admin/login`). Add `Authorization: Bearer <token>` header.

| Endpoint | Method | Description |
|---|---|---|
| `/api/harbor/projects` | GET/POST | Project list |
| `/api/harbor/{project}/repositories` | GET/POST | Repository list |
| `/api/harbor/{project}/repositories/{repository}/tags` | GET/POST | Tag list (double-encode `/` as `%2F`) |
| `/api/harbor/{project}/repositories/{repository}/tags/{tag}/scan` | POST | Trigger image scan |
| `/api/harbor/{project}/repositories/{repository}/tags/{tag}/scan` | GET | Get scan report |

---

## Registry Module (`/api/registry`)

> **Auth:** all Registry endpoints require a Bearer Token with the `registry.read` scope (the existing Image repository query scope is reused, so tokens that already hold `registry.read` keep working for both registry types — nothing is re-issued). Since v2.11.4 the CD service credential **includes `registry.read` by default**, and existing credentials are healed on the first bootstrap after upgrading, so the service credential can call this module directly. Add the `Authorization: Bearer <token>` header.
>
> **Relationship to `/api/harbor`:** this module dispatches on the global registry type (`ci_app_settings.registry_type`: `harbor` | `registry`) and works for **both** Harbor and standard OCI Distribution (`registry:2`). `/api/harbor` keeps its Harbor-only contract (scan trigger / scan report exist for Harbor only), so existing integrators need no change. On a `registry:2` deployment use this module to list projects / repositories / tags.

| Endpoint | Method | Description |
|---|---|---|
| `/api/registry/projects` | GET/POST | Project list. Harbor returns Harbor projects; `registry:2` derives them by de-duplicating the first path segment of every name in `/v2/_catalog` (the protocol has no project concept) |
| `/api/registry/{project}/repositories` | GET/POST | Repository list (**short names, project prefix stripped**, same convention as `/api/harbor`) |
| `/api/registry/{project}/repositories/{repository}/tags` | GET/POST | Tag list. Pass the short name as `repository`; when the short name contains `/` (e.g. `a/b` for `mycode/a/b`) it must be double-encoded as `%252F` |

Status codes (identical to `/api/harbor/*`, so the same endpoint never changes status code with the registry type):

| Status | Meaning |
|---|---|
| `200` | Array of names / tags |
| `400` | Invalid project name / repository short name (`..`, an empty segment or characters other than the path separators); `/api/harbor/*` keeps its existing contract and does not validate |
| `403` | Current user / token lacks the `ci.build-records.pull` permission |
| `409` | Registry `url` not configured (a configuration problem, not a service failure) |
| `500` | Provider business error (project/repository missing, `/v2/_catalog` disabled, upstream auth failure, …); returns `i18n_key` (`api.upstream_error`) and `params.detail` |
| `502` | Connection-level failure (provider unreachable, mapped uniformly by middleware) |

> **`registry:2` notes:**
> - The project list depends on `/v2/_catalog`. When it is disabled on the registry (the default in most production setups) the endpoint returns `500` (`i18n_key` is `api.upstream_error`, with the original reason in `params.detail`); in that case query tags directly by full repository name.
> - Tag order is decided by the registry (it is *not* "most recently pushed first" — only Harbor does that). Do not assume an order; determine the newest tag from the digest/creation time or pass one explicitly.
> - Single-segment root repositories (e.g. `/v2/static/tags/list`, whose full name has no `/`) are not counted as projects — they have no first segment to attribute.

**curl examples:**

```bash
# Project list
curl "http://URL/api/registry/projects" -H "Authorization: Bearer $TOKEN"

# Repository list
curl "http://URL/api/registry/mycode/repositories" -H "Authorization: Bearer $TOKEN"

# Tag list (omit encoding when the short name has no /; use %252F when it does)
curl "http://URL/api/registry/mycode/repositories/diagnosis-runtime/tags" -H "Authorization: Bearer $TOKEN"
```

---

## Integration-Service Contract Module (`/api/integration`)

> **Purpose:** lets integration services such as CD check at runtime whether Glue has authorized them and with which provisioning mode — **without reading the shared `ci_integrated_services` table** (table name, columns and driver are all coupling surfaces: a CI schema change can break CD, and a split deployment would break it outright). CI stays the sole writer of the contract; consumers read this one narrow endpoint.

| Endpoint | Method | Description |
|---|---|---|
| `/api/integration/services/{service}` | GET | Integration-service contract state (`service` currently only supports `cd`) |

Response (wrapped in `data` with `format=json`; `raw`, the default, outputs the object directly):

```json
{
  "service": "cd",
  "enabled": true,
  "provision": "auto",
  "token_active": true,
  "updated_at": "2026-10-14 10:00:00",
  "registry_type": "harbor",
  "registry_url": "https://hub.example.com"
}
```

**Verdict semantics (consumers must implement exactly this — do not invent your own reading):**

| Response | Meaning | Consumer action |
|---|---|---|
| `200` + `enabled=false` | **Not enabled** (no contract row, or `enabled=0` — indistinguishable by design) | Refuse to serve (zero DDL); `provision` is normalized to `auto` here for log wording only and **must not** be used to create tables |
| `200` + `enabled=true` + `provision=auto` | Authorized to **create tables automatically / backfill missing columns** | DDL allowed |
| `200` + `enabled=true` + `provision=manual` | DDL forbidden | Operator-provisioned tables only; a missing table means "not deployed" |
| `404` | Service name not in the whitelist (configuration mistake) | **Never treat as "not enabled"**: a mistyped service name would silently degrade into "always not enabled" with no signal |
| `401` / `403` | Invalid token / missing `build.read` scope | Fix the credential first; do not change business decisions based on it |
| Any other error (including 404/405 from an older CI without this endpoint, or network failures) | Endpoint unavailable | **Fall back to the previous mechanism** (read the contract table directly); never treat "endpoint unavailable" as "not enabled" |

> - **Scope:** reuses `build.read` (CD's service credential already holds it, so no privilege extension is needed); the controller re-checks `ci.build-records.pull`, injected automatically from the scope.
> - **`token_active` is advisory only** (liveness of the credential bound to the contract row — e.g. to show "credential invalid, re-enable the integration service in CI"). It is normally the same credential the caller is using (otherwise this call would already have been rejected), so it must **never** be used as a gate condition.
> - The endpoint deliberately **omits** `token_id` / `token_name` / `token_scopes` / `updated_by` (management-side fields, see `/api/admin/integrated_services/{service}`). Field names mirror that endpoint's subset so consumers using both channels can share one mapping.
> - **`registry_type` / `registry_url` (since v2.11):** registry type (`harbor` | `registry`) and base URL. Glue is the source of truth for the image registry (pushes are performed by Glue's build tasks), so consumers must prefer the contract values and treat local environment variables only as a fallback when the endpoint is unavailable (older CI / network failure). **Both fields are delivered only when the credential holds the Image repository query scope (registry.read, which governs both Harbor and registry:2 queries)** — consumers connect to the registry directly with their own credentials once they have the address and never pass through Glue again, so the gate has to sit at delivery; without that scope, or when no registry is configured, both are empty strings. Since v2.11.4 the CD service credential carries that scope by default (existing credentials are healed on the first bootstrap after upgrading), so no manual grant is needed. The four contract elements (service / enabled / provision / token_active) are unaffected by that scope. Authentication for `registry:2` is auto-detected by the consumer per the Docker Auth specification and is never carried by the contract.

---

## Admin Module (`/api/admin`)

All admin endpoints (except `login` and `logout`) require Bearer Token (obtained via `POST /api/admin/login`).

### Login

```
POST /api/admin/login
```

Request body:
```json
{
  "username": "admin",
  "password": "your_password"
}
```

Response:
```json
{
  "token": "a1b2c3...(64-char hex)",
  "role": "admin",
  "user": "admin",
  "is_root": true,
  "permissions": ["ci.manage", "ci.users.manage", "..."]
}
```

Token expires in 24 hours. `super_admin` role returns `"*"` for permissions.

### Admin Endpoints

| Endpoint | Method | Description |
|---|---|---|
| `/api/admin/login` | POST | Login (public, no auth) |
| `/api/admin/logout` | POST | Logout, revoke token (public, no auth) |
| `/api/admin/password` | PUT | Change own password (requires old password) |
| `/api/admin/job_git_map` | GET | Mapping list (supports `?search=&platform=&provider=&page=&per_page=`) |
| `/api/admin/job_git_map` | POST | Add mapping |
| `/api/admin/job_git_map` | PUT | Update mapping (requires `_original_job_name`) |
| `/api/admin/job_git_map` | DELETE | Delete mapping (`?job_name=...`) |
| `/api/admin/discover` | POST | Auto-discover Jenkins jobs |
| `/api/admin/custom_builds` | GET | Custom_Push build records (supports `?page=&per_page=`; requires `ci.build-records.push`) |
| `/api/admin/security_checks` | GET | Security scan audit records (supports `?project=&check_type=&state=&writeback=&exclude=&page=&per_page=`) |
| `/api/admin/platform_versions` | GET/PUT | Platform API version config |
| `/api/admin/platform_versions/probe` | GET | Actually probe Harbor / Jenkins versions (slow, separate endpoint — kept apart from the millisecond config-state list so an unreachable platform doesn't stall the whole page; requires `ci.platform.edit`) |
| `/api/admin/build_mode` | GET/PUT | Build mode (enabled CI source set, e.g. jenkins,gitlab_ci,gitea_ci,github_actions) |
| `/api/admin/platform_config` | GET/PUT | Platform access status (masked — only each platform's `configured` boolean, never URL/account/credential) + platform-level tag settings (cleanup/backfill switches, log keyword) and API access log settings; PUT updates only keys explicitly present in the body to avoid clobbering each other (requires `ci.platform-config`) |
| `/api/admin/data_config` | GET | Database schema status (renamed from ~~`/api/admin/system_info`~~ in v2.11.8) (driver / schema version / is_current / migration mode `auto_migrate` (the effective `DB_AUTO_MIGRATE` value) / PHP version / core table presence / probe-list self-check `schema_list_drift` (whether the AppConfig table constants and the probe list agree — the data source of the admin "Table Consistency" row); requires `ci.system`) |
| `/api/admin/platform_connections` | GET/PUT | Platform connection config (six platforms plus registry type switching; addresses and credentials encrypted in `ci_platform_connections`; requires `ci.platform-config`) |
| `/api/admin/oidc_config` | GET/PUT | OIDC / SSO config (issuer, id_token TTL, client whitelist; requires `ci.platform-config`) |
| `/api/admin/display_timezone` | GET/POST | Read / save display timezone; requires `ci.system` |
| `/api/admin/writeback_queue` | GET | List the async Git commit status write-back queue; requires `ci.system` |
| `/api/admin/writeback_queue/{id}/retry` | POST | Retry one write-back queue item; requires `ci.system` |
| `/api/admin/migrate` | POST | Manually sync the schema (create missing tables + back-fill columns/indexes + seed permissions + mark schema current; answers 409 pointing at `php cli/migrate.php` when the account lacks DDL privileges; super_admin only) |
| `/api/admin/backup` | POST | Manually run a database backup (zip archive, keeps the most recent 10; when CD is enabled an extra CD-library archive is produced; super_admin only) |
| `/api/admin/backups` | GET | List generated database backup files (super_admin only) |
| `/api/admin/integrated_services/{service}` | GET | Integrated service enablement status (currently only `cd`; returns enabled / provision (auto|manual) / default_provision (derived from the current migration mode) / bound token soft reference plus the credential triad (`token_exists` / `token_enabled` / `token_expired`) and liveness `token_active` (= exists && not disabled && not expired) / scopes that will be granted on enable; a missing row yields the enabled=false default state; requires `ci.system`) |
| `/api/admin/tag_cleanup` | POST | Run stale tag cleanup once, on demand (equivalent to `cli/cleanup-pipeline-tags.php`; returns 409 and skips safely when the switch is off or Harbor is unconfigured; requires `ci.platform-config`) |
| `/api/admin/tag_backfill` | POST | Run image tag log backfill once, on demand (equivalent to `cli/backfill-pipeline-tags.php`; same guards, fills missing tags only and never overwrites scan results; requires `ci.platform-config`) |
| `/api/admin/operation_logs` | GET | Operation audit log (filter by `?username=&action=&result=&operator_type=&date_from=&date_to=&page=&per_page=`; requires `ci.operation-logs`) |
| `/api/admin/deploy_logs` | GET | CD deploy record audit list (read-only, fetched from CD's `/api/integration/deploy-logs` endpoint, never reading CD tables directly; filter by `?project=&status=&deploy_type=&date_from=&date_to=&page=&per_page=`; requires `ci.deploy-logs`) |
| `/api/admin/api_access_logs` | GET | API token access audit list (returns only audit fields such as the token display name — never token plaintext/hash/body/query; filter by `?result=&method=&token_name=&route=&date_from=&date_to=&page=&per_page=`; requires `ci.api-logs`) |
| `/api/admin/users` | GET | User list (admin sees all; non-admin cannot see admin users) |
| `/api/admin/users` | POST | Create user (body: `username`, `password`, `role`, `systems`) |
| `/api/admin/users/{username}` | PUT | Update user (body: `password` and/or `role`) |
| `/api/admin/users/{username}` | DELETE | Delete user (cannot delete root account or self) |
| `/api/admin/users/{username}/password` | PUT | Reset another user's password (body: `new_password`, min 8 chars; super_admin only) |
| `/api/admin/users/{username}/status` | PUT | Enable / disable a user (body: `enabled: true|false`, `status: 1|0` also accepted; disabling signs the user out immediately; root cannot be disabled; requires `ci.users.manage_admin`) |
| `/api/admin/roles` | GET | Role list |
| `/api/admin/roles` | POST | Create custom role (requires `ci.users.manage_admin`) |
| `/api/admin/roles/{id}` | PUT | Update role permissions (full replacement, requires `ci.users.manage_admin`) |
| `/api/admin/roles/{id}` | DELETE | Delete custom role (requires `ci.users.manage_admin`) |
| `/api/admin/permissions` | GET | Permission list (with `is_builtin` / `created_at`) + implied rules (`implied` / `builtin_implied`) (requires `ci.permissions.list`) |
| `/api/admin/permissions` | POST | Register permission (body: `perm_key`, `description`, `parent_key?`; updates and preserves first registration time if it already exists; requires `ci.permissions.register`) |
| `/api/admin/permissions/{perm_key}` | DELETE | Delete permission (builtin keys cannot be deleted, registered ones can; cascades role_permissions/implied_rules; requires `ci.permissions.register`) |
| `/api/admin/implied_rules` | POST | Create implied rule (body: `source_key`, `target_key`; requires `ci.permissions.rules`) |
| `/api/admin/implied_rules` | DELETE | Delete implied rule (`?source_key=&target_key=`; builtin implied rules cannot be deleted, user-added ones can; requires `ci.permissions.rules`) |
| `/api/admin/me/permissions` | GET | Get current user's permissions (super_admin returns wildcard `"*"`) |

### Permission Checks

- Creating/updating/deleting **admin** users requires `ci.users.manage_admin` permission
- Creating/updating custom roles requires `ci.users.manage_admin` permission
- Permission management requires corresponding `ci.permissions.*` permissions

---

## RBAC Module (`/api/rbac`)

> **For CD service accounts only**: lets trusted services such as Devops-Glue CD manage CD users and roles; not intended for the browser-based admin panel. Authentication accepts **API tokens only** (must carry the `rbac.user.write` scope — see "API Token Management" below); calls made with a logged-in session token always return 403. Unlike the interactive `/api/admin/users` backend, users created / updated here always get `systems: cd`, and creating or deleting `super_admin` is forbidden; passwords must be at least 8 characters.
>
> **Security boundaries since v2.8.1**: update / delete endpoints only operate on accounts whose `systems` contains `cd` (non-CD accounts return 403). The former `verify-password` endpoint has been removed — CD now verifies its own account passwords locally and no longer needs CI-side password checks.

| Endpoint | Method | Description |
|---|---|---|
| `/api/rbac/users` | POST | Create a CD account (body: `username`, `password`, `role`) |
| `/api/rbac/users` | GET | List CD accounts |
| `/api/rbac/users/{username}` | GET | Get one account |
| `/api/rbac/users/{username}` | PUT | Update an account (body: `password` and/or `role`) |
| `/api/rbac/users/{username}` | DELETE | Delete an account (root / super_admin protected) |
| `/api/rbac/roles` | GET | List available roles |
| `/api/rbac/roles/{name}/permissions` | GET | Permission keys granted to a role (used by CD to converge and map session permissions; 404 when the role does not exist, `["*"]` wildcard for `super_admin`) |

---

## OAuth2 / OIDC Module (`/oauth`, `/.well-known`)

> Lets external systems log in with Glue accounts (OAuth2 authorization code flow), and provides OIDC auto-discovery for Jenkins oic-auth / Harbor OIDC / GitLab OmniAuth. See [Single-Sign-On](Single-Sign-On.md) for full configuration and flow details.

| Endpoint | Method | Description |
|---|---|---|
| `/oauth/authorize` | GET | Authorization code flow: render the consent page (browser redirect) |
| `/oauth/authorize` | POST | Submit authorization (username/password login + approve/deny; shares the 5-attempts/15-minutes login lockout with the login endpoint) |
| `/oauth/token` | POST | Exchange authorization code for an access token |
| `/oauth/userinfo` | GET/POST | User info (access-token authenticated; both GET and POST are registered for clients that send userinfo requests via POST) |
| `/oauth/userinfo/emails` | GET | GitHub-style emails sub-endpoint (for clients that fetch email via the GitHub emails flow) |
| `/.well-known/openid-configuration` | GET | OIDC discovery document (public) |
| `/.well-known/jwks.json` | GET | OIDC signing keys (public keys only, no private key) |

---

## API Token Management (Service Accounts / Third-Party)

> For CD system service accounts (Jenkins / GitLab CI scripts) or third-party systems. API tokens are **independent of the RBAC permission system** — they carry an endpoint permission list (scope) directly and are not tied to any user or role.
>
> Only **super_admin** can create / revoke / delete tokens via the admin UI (the "API Management" menu) or the endpoints below.

### Core Concepts

- Plaintext tokens use a `dg_` prefix + 64 hex chars, e.g. `dg_8f3a…`.
- The server stores only the `sha256(plaintext)` hash — **the plaintext is returned exactly once** at creation; save it immediately.
- Tokens may set an expiry (`expires_at`, Unix seconds); empty means never expires.
- Tokens are sent via the standard `Authorization: Bearer <token>` header, sharing the same auth entry point as admin login tokens.

### Scope Catalog (selected when creating a token)

| Scope key | Description | Endpoints covered |
|---|---|---|
| `main` | MAIN (read-only) | `/api/main/*` |
| `git` | GIT (read-only: branches / tags / refs) | `/api/git/*` |
| `registry.read` | Image repository query | `/api/harbor/*` (except scan trigger), `/api/registry/*` (works for both registry types) |
| `harbor.scan` | Harbor scan trigger | `POST /api/harbor/{project}/repositories/{repo}/tags/{tag}/scan` |
| `build.read` | Build read + integration-service contract | `/api/build/*` (except write/report below), `/api/integration/*` |
| `build.write` | Build execution | `trigger` / `retry` / `cancel` / `resolve-tag` |
| `build.report` | Build report | `scan-sync` / `registry-sync` / `commit-status` / `report` (CI script callbacks) |
| `rbac.user.write` | CD service-account management | create/read/update/delete users and list roles via `/api/rbac/*` |

> **Notes:**
> - `/api/health` needs no scope — any valid token works; `/api/health/static` is likewise forbidden for API tokens (fail-closed, 403).
> - `/api/admin/*` (admin endpoints) are **always forbidden** for API tokens (fail-closed), returning 403 regardless of scopes.
> - Unknown paths are also fail-closed (403).
> - A token may hold multiple scopes; scopes do not imply each other.

### Admin Endpoints (super_admin only)

| Endpoint | Method | Description |
|---|---|---|
| `/api/admin/api_tokens/scopes` | GET | Return the selectable scope catalog (`{"scopes":[{"key":"main","label":"MAIN (read-only)"},…]}`) |
| `/api/admin/api_tokens` | GET | List tokens (**no plaintext**, returns `{"tokens":[…]}`) |
| `/api/admin/api_tokens` | POST | Create a token, returns one-time plaintext |
| `/api/admin/api_tokens/{id}/scopes` | PUT | **Edit scopes**: metadata only (plaintext and sha256 digest unchanged, **no need to replace the token**, the next request is checked against the new scopes); every scope must come from the catalog and at least one is required (otherwise 400); 404 when the token does not exist |
| `/api/admin/api_tokens/{id}/revoke` | POST | Revoke (**disable**, keeps the record and its digest; it is **restorable**: an integrated-service credential disabled this way is restored to the *very same* token when that service is enabled again — the original plaintext keeps working), returns `{"ok":true}` |
| `/api/admin/api_tokens/{id}/scopes` | PUT | Edit a token's scope set (at least one scope required; super_admin only) |
| `/api/admin/api_tokens/{id}` | DELETE | Delete (**hard delete** the record; the digest goes with it and cannot be recovered → the integrated service can only be given a **newly issued** credential on the next enable), returns `{"ok":true}` |
| `/api/admin/integrated_services/{service}/enable` | POST | Enable an integrated service: in one transaction it upserts the contract row (provision defaults to auto/manual per the current `DB_AUTO_MIGRATE`, overridable via body) and takes one of three paths — ① first enable: issues a service token restricted to build.read / build.write / git / rbac.user.write / registry.read and returns the plaintext `token` once; ② **restore from freeze**: the row is disabled and the credential was merely disabled (revoked) and is not expired → the **same credential is restored** (its original plaintext becomes valid again, no CD change needed), replying `reused=true` with `token: null`; ③ **re-issue after a burn**: the credential was revoked (while the row stayed enabled) / deleted / expired → the old credential is retired, a new one is issued and re-bound in the same transaction, replying `reissued=true` plus the new plaintext. 409 only when already enabled **with a valid credential**; super_admin only |
| `/api/admin/integrated_services/{service}/disable` | POST | Disable (freeze): in one transaction sets enabled=0 and **disables** (**not** burns) the bound token — both the credential row and the binding are kept, so enabling again restores the very same token (no CD change; to burn/rotate it, revoke or delete that token first); no tables or data are deleted; 409 when not enabled; super_admin only |

#### Create Token

Request body:

```json
{
  "name": "jenkins-scan-bot",
  "scopes": ["main", "registry.read", "harbor.scan", "build.report"],
  "expires_at": 1786579200,
  "note": "Used by the Jenkins scan writeback script"
}
```

- `name` required; `scopes` array (invalid keys are dropped); `expires_at` optional (Unix seconds, empty = never); `note` optional.

Response (**plaintext shown only once**):

```json
{
  "id": 1,
  "token": "dg_8f3a4b1c…（64 hex chars）"
}
```

#### Edit Token Scopes

Request body:

```json
{
  "scopes": ["main", "build.read"]
}
```

- Only the `scopes` column changes (**metadata**): the plaintext token and its sha256 digest stay the same, so callers **do not need a new token** — the very **next request** is checked against the new scopes. Use it to grant or withdraw permissions on an already-issued token (writeback scopes such as `build.report` are a good fit for temporary grants).
- `scopes` must **all** come from the catalog and contain **at least one** entry: an unknown key returns 400 ("Unknown scope selected, please re-select"), an empty set returns 400 ("Select at least one scope"). This deliberately differs from creation, where invalid keys are silently dropped: editing is a **permission grant/withdraw** action, so a mis-tick must fail loudly instead of silently widening or narrowing access. Use *revoke* to make a token unusable.
- An unknown token returns 404 ("Token not found or already deleted"). super_admin only; every edit writes the `update_api_token_scopes` operation-log entry (including the stored scope list).

Response:

```json
{
  "ok": true,
  "id": 1,
  "scopes": ["main", "build.read"]
}
```

### Usage Examples

```bash
# ① super_admin login (for admin endpoints)
ADMIN_TOKEN=$(curl -s -X POST "http://URL/api/admin/login" \
  -H "Content-Type: application/json" \
  -d '{"username":"admin","password":"your_password"}' | jq -r '.token')

# ② Create an API token (returns one-time plaintext)
NEW_TOKEN=$(curl -s -X POST "http://URL/api/admin/api_tokens" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer $ADMIN_TOKEN" \
  -d '{"name":"jenkins-scan-bot","scopes":["main","registry.read","harbor.scan","build.report"]}' \
  | jq -r '.token')

# ③ Call business endpoints with the API token (same as admin login token)
curl "http://URL/api/main/map/list" \
  -H "Authorization: Bearer $NEW_TOKEN"

# Trigger Harbor scan (requires harbor.scan scope)
curl --max-time 60 --connect-timeout 10 -X POST "http://URL/api/harbor/mycode/repositories/diagnosis-runtime/tags/v1.0.0/scan" \
  -H "Authorization: Bearer $NEW_TOKEN"

# Write back scan results (requires build.report scope, called from CI scripts)
# ci_status is REQUIRED: success=artifact+writeback, failed/running=writeback only (no artifact)
curl --max-time 60 --connect-timeout 10 -X POST "http://URL/api/build/static/scan-sync" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer $NEW_TOKEN" \
  -d '{
    "ci_status": "success",
    "tag": "v1.0.0",
    "pipeline_iid": 42,
    "sha": "abc123def"
  }'

# Base write-back for any registry (no scan results read; use this for registry:2)
curl --max-time 60 --connect-timeout 10 -X POST "http://URL/api/build/static/registry-sync" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer $NEW_TOKEN" \
  -d '{
    "ci_status": "success",
    "tag": "v1.0.0",
    "pipeline_iid": 42,
    "sha": "abc123def"
  }'

# Custom Push CI result report (requires build.report scope, custom_push only)
curl --max-time 60 --connect-timeout 10 -X POST "http://URL/api/build/php/myapp/report" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer $NEW_TOKEN" \
  -d '{"pipeline_iid":123,"status":"success","finished_at":"2026-08-18T10:05:12+08:00","exit_code":0,"log_url":"https://ci.example.com/build/123/log","tag":"v1.0.0","env":"prod"}'

# ④ Edit token scopes (metadata only: no token replacement needed, effective on the next request)
curl -X PUT "http://URL/api/admin/api_tokens/1/scopes" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer $ADMIN_TOKEN" \
  -d '{"scopes":["main","build.read"]}'

# ⑤ Revoke a token (disable, keeps the record)
curl --max-time 60 --connect-timeout 10 -X POST "http://URL/api/admin/api_tokens/1/revoke" \
  -H "Authorization: Bearer $ADMIN_TOKEN"

# ⑥ Delete a token (hard delete the record)
curl -X DELETE "http://URL/api/admin/api_tokens/1" \
  -H "Authorization: Bearer $ADMIN_TOKEN"
```

> **Note:** If a token lacks the required scope for an endpoint, it returns `403` (`{"code":403,"i18n_key":"api_token.scope_forbidden","params":{}}`). Admin endpoints always return 403 for API tokens.

---

## Quick Test Commands

```bash
# Login and get token
TOKEN=$(curl -s -X POST "http://URL/api/admin/login" \
  -H "Content-Type: application/json" \
  -d '{"username":"admin","password":"your_password"}' | jq -r '.token')

# Health check (requires auth; admin login token or any valid API token)
curl "http://URL/api/health" \
  -H "Authorization: Bearer $TOKEN"

# Static health info (no external probing; admin login token only)
curl "http://URL/api/health/static" \
  -H "Authorization: Bearer $TOKEN"

# Trigger build (POST JSON, requires auth)
curl --max-time 60 --connect-timeout 10 -X POST "http://URL/api/build/static/trigger" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer $TOKEN" \
  -d '{"ref":"master","variables":{"branches":"master"}}'

# Query job variables (requires auth)
curl "http://URL/api/build/static/variables" \
  -H "Authorization: Bearer $TOKEN"

# Query Git branches via build endpoint (requires auth)
curl "http://URL/api/build/static/branches" \
  -H "Authorization: Bearer $TOKEN"

# Query Git branches via git endpoint (requires auth)
curl "http://URL/api/git/static/branches" \
  -H "Authorization: Bearer $TOKEN"

# Query mapping (requires auth)
curl "http://URL/api/main/map/list" \
  -H "Authorization: Bearer $TOKEN"

# Query configured Git platforms (requires auth)
curl "http://URL/api/main/git/platforms" \
  -H "Authorization: Bearer $TOKEN"

# Query platform discovery (requires auth)
curl "http://URL/api/main/git/discovery" \
  -H "Authorization: Bearer $TOKEN"

# Build job list (requires auth)
curl "http://URL/api/build/jobs/list" \
  -H "Authorization: Bearer $TOKEN"

# Build config mode (requires auth)
curl "http://URL/api/build/config-mode" \
  -H "Authorization: Bearer $TOKEN"

# Harbor projects (requires auth)
curl "http://URL/api/harbor/projects" \
  -H "Authorization: Bearer $TOKEN"

# Harbor tags (requires auth)
curl "http://URL/api/harbor/mycode/repositories/diagnosis-runtime/tags" \
  -H "Authorization: Bearer $TOKEN"

# Projects / repositories / tags for any registry type (Harbor or registry:2)
# Requires auth with scope=registry.read
curl "http://URL/api/registry/projects" -H "Authorization: Bearer $TOKEN"
curl "http://URL/api/registry/mycode/repositories" -H "Authorization: Bearer $TOKEN"
curl "http://URL/api/registry/mycode/repositories/diagnosis-runtime/tags" -H "Authorization: Bearer $TOKEN"

# Trigger Harbor scan (requires auth)
curl --max-time 60 --connect-timeout 10 -X POST "http://URL/api/harbor/mycode/repositories/diagnosis-runtime/tags/v1.0.0/scan" \
  -H "Authorization: Bearer $TOKEN"

# Get Harbor scan report (requires auth)
curl "http://URL/api/harbor/mycode/repositories/diagnosis-runtime/tags/v1.0.0/scan" \
  -H "Authorization: Bearer $TOKEN"

# Commit status write-back (requires auth)
curl --max-time 60 --connect-timeout 10 -X POST "http://URL/api/build/static/commit-status" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer $TOKEN" \
  -d '{"sha":"abc123","state":"success","context":"security-scan","description":"No vulnerabilities"}'

# CORS preflight (no auth; CorsMiddleware returns 204 before routing/authentication)
curl -X OPTIONS "http://URL/api/main/jobs/list" -H "Origin: http://example.com" -v
# The subsequent GET/POST request still requires Authorization: Bearer $TOKEN
```
