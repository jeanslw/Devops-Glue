# Devops-Glue API Admin Manual

> This manual is organized in a "from zero to usable" order, covering the installation, initialization, and full configuration of Devops-Glue API. Once you complete it in order, you will be able to: log in to the admin panel, connect CI / Git / Harbor platforms, configure build mode and mapping, manage permissions and roles, issue API tokens, and have the companion Devops-Glue CD call it correctly.\
> *Version:v2.11.8 Last updated：2026-12-04*

## Table of Contents

1. [Overview](#1-overview)
2. [Prerequisites](#2-prerequisites)
3. [Get the Code and Install Dependencies](#3-get-the-code-and-install-dependencies)
4. [Configure Environment Variables](#4-configure-environment-variables)
5. [Prepare the Database](#5-prepare-the-database)
6. [Start the Service](#6-start-the-service)
7. [First Boot and Auto-Initialization](#7-first-boot-and-auto-initialization)
8. [Log In to the Admin Panel](#8-log-in-to-the-admin-panel)
9. [Connect CI Platforms](#9-connect-ci-platforms)
10. [Connect Git Platforms](#10-connect-git-platforms)
11. [Connect the Image Registry](#11-connect-the-image-registry)
12. [Configure Build Mode](#12-configure-build-mode)
13. [Configure Mapping](#13-configure-mapping)
14. [Permissions and Roles (RBAC)](#14-permissions-and-roles-rbac)
15. [Create API Tokens](#15-create-api-tokens)
16. [Connect Devops-Glue CD](#16-connect-devops-glue-cd)
17. [Verify Everything Works](#17-verify-everything-works)

Appendices:

- [Appendix A: Environment Variables Reference](#appendix-a-environment-variables-reference)
- [Appendix B: CORS Configuration](#appendix-b-cors-configuration)
- [Appendix C: Multi-Environment Deployment](#appendix-c-multi-environment-deployment)
- [Appendix D: Custom Git Platform Integration](#appendix-d-custom-git-platform-integration)
- [Appendix E: Single Sign-On (OAuth2 / OIDC)](Single-Sign-On.md)

---

## 1. Overview

Devops-Glue API is a Slim4-based unified API layer that provides a single management entry point for Jenkins / GitLab CI pull-based builds plus Custom_Push push-based builds (theoretically supporting all CI), GitLab / Gitee / GitHub / Gitea multi-platform code, and the Harbor image registry — covering the full CI-to-CD flow. It is a CI enhancement component; the complete system requires the companion deployment service [Devops-Glue CD](https://gitee.com/jeanslw/devops_cd).

| Devops-Glue API | Devops-Glue CD |
|:---:|:---:|
| v2.11.8 | v1.6.5 |
| v2.11.7 | v1.6.4 |
| v2.11.6 | v1.6.3 |
| v2.11.5 | v1.6.2 |
| v2.11.4 | v1.6.2 |
| v2.11.3 | v1.6.1 |
| v2.11.2 | v1.6.1 |
| v2.11.1 | v1.6.1 |
| v2.11.0 | v1.6.1 |
| v2.10.0 | v1.6.0 |
| v2.9.0 | ≥v1.6.0 |
| v2.8.9 | v1.5.7 |
| v2.8.8 | ≥v1.5.6 |
| v2.8.7 | v1.5.x |
| v2.8.6 | v1.5.x |
| v2.8.5 | v1.5.x |
| v2.8.4 | v1.5.x |
| v2.8.3 | v1.5.x |
| v2.8.2 | v1.5.x |
| v2.8.1 | v1.5.x |
| v2.8.0 | v1.5.x |
| v2.7 | v1.5 |
| v2.6 | v1.4 |
| v2.5 | v1.3 |
| v2.4 | v1.2 |

> Version correspondence: Devops-Glue API v2.8.x maps to CD v1.5.1 (v2.8.1 is a security-fix release), v2.7 maps to CD v1.5, v2.6 maps to CD v1.4, v2.5 maps to CD v1.3, and v2.4 maps to CD v1.2. You can view each platform's API version on the admin panel's "Platform Versions" page.

---

## 2. Prerequisites

| Component | Version requirement |
|---|---|
| PHP | 8.1+ (the Docker image uses 8.3) |
| Database | SQLite / MySQL 8.0+ / MariaDB 10.4+ (`DB_DRIVER` is required; the example template uses `mysql`) |
| Jenkins | v2.60+ |
| GitLab | v9.0+ (API v4) |
| Harbor | v1.10.1 / v2.x |

> **Note:** Jenkins / GitLab / Harbor URLs must be reachable from the Devops-Glue container.

---

## 3. Get the Code and Install Dependencies

```bash
# 1. Clone
git clone https://github.com/jeanslw/Devops-Glue.git
cd Devops-Glue

# 2. Install dependencies
composer install
```

---

## 4. Configure Environment Variables

```bash
cp config/app.env.example config/app.env
```

Edit `config/app.env` and fill in at least the following key items:

- **Admin panel**: `ADMIN_USER` / `ADMIN_PASSWORD` (creates the root admin account on first boot only; the database takes precedence afterwards)
- **Database**: `DB_DRIVER` / `DB_HOST` / `DB_PORT` / `DB_NAME` / `DB_USER` / `DB_PASS` (for MySQL); Docker Compose additionally requires `DB_ROOT_PASS` (MySQL root password, used only on first-time volume init)
- **Sensitive-field encryption key**: `DATA_ENC_KEY` (base64-encoded 32 bytes; fail-closed when missing — see [Appendix A](#appendix-a-environment-variables-reference))
- **Reverse proxy**: `TRUSTED_PROXY_HOPS` (set 1 behind a reverse proxy such as nginx, 0 for direct access — see Appendix A)
- **OIDC signing key**: `OIDC_RSA_PRIVATE_KEY` / `OIDC_KEY_FILE` (never migrated to the DB; all replicas must use the same key — see [Appendix A](#appendix-a-environment-variables-reference))

> **Since v2.10.0**: the Jenkins / Git / Harbor connections and the OIDC/SSO configuration are no longer written in env — after logging in, maintain them on the "System Configuration → Platform Management" page (see chapters 9–11). When upgrading from an older version, re-enter the old env values there or import them once with `php cli/migrate-platform-connections.php` / `php cli/migrate-oidc.php`.

See [Appendix A](#appendix-a-environment-variables-reference) for the full list and descriptions.

---

## 5. Prepare the Database

Two databases are supported, selected by `DB_DRIVER`:

- `DB_DRIVER=mysql`: Docker Compose auto-starts MySQL 8.4 and creates the database. MariaDB 10.4+ is also fully supported. Fill in `DB_HOST` / `DB_PORT` / `DB_NAME` / `DB_USER` / `DB_PASS` / `DB_ROOT_PASS` in the root `app.env`. `DB_PASS` and `DB_ROOT_PASS` **have no defaults — when either is empty the `env-check` preflight container prints bilingual (Chinese/English) guidance and aborts startup (the mysql container never runs)**: the root account is separated from the application account (`MYSQL_USER`, `devops` by default), and the application connects as the application account. These passwords take effect only on first initialization of the mysql volume; an **existing volume never re-runs the init scripts**, so if `DB_USER` / `DB_PASS` changed, sync the account inside MySQL as shown below (replace the placeholders with the values from the root `.env`) or rebuild the volume after a backup.
- `DB_DRIVER=sqlite`: Data file at `config/data/data.db`, no extra database service required. **Suitable only for single-node demos / low-concurrency use**: concurrent writes from multiple php-fpm workers and the worker container's task loops serialize on file locks, and heavy write load hits `database is locked`; the database file must not be placed on NFS or other network filesystems with unreliable `fcntl` locks. **Production must use MySQL/MariaDB**; multiple web replicas are supported on MySQL only and are not viable on SQLite.

**Creating / updating the account by hand on an existing volume** (run inside the `mysql` container; replace `<DB_USER>` / `<DB_PASS>` / `<DB_NAME>` with the values from the root `.env`):

```bash
docker compose exec mysql mysql -uroot -p
```

```sql
CREATE USER IF NOT EXISTS '<DB_USER>'@'%' IDENTIFIED BY '<DB_PASS>';
ALTER USER '<DB_USER>'@'%' IDENTIFIED BY '<DB_PASS>';
GRANT ALL PRIVILEGES ON `<DB_NAME>`.* TO '<DB_USER>'@'%';
FLUSH PRIVILEGES;
```

`DB_AUTO_MIGRATE` controls table creation:

- `true` (default): auto-create tables and seed data on first boot.
- `false`: run the init scripts under `database/` (`mysql_init.sql` or `sqlite_init.sql`) yourself; seed data is still applied on boot (the applied version is recorded under `seed_version`, so re-seeding is skipped once it matches).

> ⚠️ **Two things to know about `false` mode**:
> 1. **Missing tables break login**: this mode never creates tables, so if the init scripts were never run (or the database is empty), `POST /api/admin/login` fails with a 500 while applying seed data — this is not a credential problem. Run `php cli/db-init.php` to get the explicit cause and the next step.
> 2. **New columns are not back-filled**: the init scripts contain only `CREATE TABLE IF NOT EXISTS`, which is a no-op on existing tables, so re-running them cannot add new columns. Use an account with DDL privileges to run `php cli/migrate.php` (it ignores `DB_AUTO_MIGRATE` and is equivalent to the "Sync Schema" button on the "Data Management → 🗄️ Database" card), ideally as a step in your deployment pipeline.

> 🔧 **About the "Sync Schema" button** ("Data Management → 🗄️ Database" card, `super_admin` only): it takes the very same `Database::migrateNow()` path as `php cli/migrate.php`, aligning the schema and the built-in seed with the **current code version** — creating missing tables, back-filling missing columns and indexes, dropping the retired legacy table (`ci_pipeline_tags`), refreshing the built-in permission/role seed, and marking `schema_version` as current (idempotent, re-runnable). **It is additive plus legacy cleanup only**: it never renames or drops columns and never changes column types or primary keys (e.g. the `admin_users.id` primary key must be changed by hand), nor does it migrate across databases — those are "manual migrations" to be performed offline with database tools, after a backup. The button executes DDL with the **application's own database account**: when that account lacks `CREATE`/`ALTER`, it answers 409 and explicitly points you to `php cli/migrate.php` (run with a privileged account) instead of a vague "migration failed". To see the impact before migrating or rolling back, run the read-only pre-check `php cli/migrate.php --dry-run` (it lists the tables and columns that would be added and writes nothing).

> 🔄 **Rollback / downgrade**: migrations here are **additive only** and **no down scripts are provided**, so "old code + new database" usually runs — but know these two things: (1) **permissions are never revoked** — during a downgrade `seedRbac()` automatically switches to **merge mode (add-only)**: permissions the new version granted to system roles such as `viewer` are kept, and mappings the current code expects are added back (custom roles are untouched); if you **stay** on the old version and want the old semantics, run `php cli/migrate.php` once (or click the button — prune converges). (2) the old code may misread status values / column semantics written by the new version (check by hand). See the FAQ entry "I need to roll back (downgrade) to an older version after an upgrade — how?" for the full procedure; `schema_ahead=true` from `GET /healthz` means "the database is newer than the code = a completed rollback", and the marker is rewritten back to the old version on the first request after the rollback, with a warning logged as an audit trail. The **version transition is always written to the operation log** (the automatic bootstrap records `schema_init` / `schema_upgrade` / `schema_downgrade` by direction; an explicit migration records `migrate_schema`; the user is always `system`, deduplicated within 10 minutes per transition) and is searchable by action name in "Log Center → Operation Log".

> **Database backup**: after logging in, click **Back up database** on the "System Configuration → Data Management → Database" card (visible to `super_admin` only) to generate a backup on demand. Both SQLite and MySQL are supported; the artifact is `devops-glue_<driver>_<datetime>.zip` (containing a pure-data `.sql` export with the same name, excluding the `ci_cache` / `ci_platform_versions` tables) saved to `BACKUP_DIR`. Under Docker the volume `./data/backups:/data/backups` lands backups in the host `./data/backups`; outside Docker without `BACKUP_DIR` they go to the repo-root `backups/` (auto-created), rolling over the latest 10 files. Backup is **export-only — there is intentionally no online restore**: restoring a database is a high-risk, high-impact event that must be performed by an administrator in person, with an audit trail, so no online restore entry is exposed. To restore, use an offline patch — contact the author to obtain it.

---

## 6. Start the Service

**Option 1: Docker Compose or Podman Compose (recommended)**

```bash
docker compose up -d --build
# or
podman compose up -d --build
```

> **The `./public` mount must be kept**: the nginx container has no application code, and the `SCRIPT_FILENAME` passed via `fastcgi_pass` is built from `$realpath_root` on nginx's own filesystem — removing this mount breaks all PHP routes with 404/502. For pure-image deployments (no source tree on the host), export `public/` from the image first (e.g. `docker run --rm --entrypoint tar devops-glue:latest -cC /app public > public.tar`) and mount that.

> **Podman version and provider**: `podman compose` requires **[Podman 4.7.0+](https://podman-desktop.io/docs/compose/running-compose)** and an external Compose provider. Use **Docker Compose v2.2.0+** as the provider and verify both with `podman --version` and `podman compose version`; this baseline supports the Compose file's `service_healthy` and `service_completed_successfully` startup gates.
>
> **Do not use stable `podman-compose` v1.6.0 for this startup path**: it maps `service_completed_successfully` to `stopped`, so a failed `env-check` is not guaranteed to block startup. The [exit-code fix](https://github.com/containers/podman-compose/commit/19bd95e9a1f220fafeb873e489691c75942e9e89) is currently only on the development branch; no released `podman-compose` minimum is declared for this fail-closed path.
>
> On WSL, configure `PODMAN_COMPOSE_PROVIDER` to the Linux-installed Docker Compose binary path, not a Windows executable that generates `D:\...` bind-mount paths.
>
> **Data volume ownership under rootless mode**: `./data/db`, `./data/cache`, `./data/backups`, `./logs/ci-platform` are bind mounts. Under rootless Podman the host UID must map to `www-data` inside the container, otherwise the entrypoint's `www-data` writability probe fails and startup aborts (with an explicit error). Two options:
>
> 1. **Prefer named volumes** (no ownership mapping involved): replace the bind mounts with named volumes (e.g. `devops-glue-db:/data/db`, declared under the top-level `volumes:`).
> 2. To keep bind mounts, map the directory owner to `www-data` (UID 33) inside the container first:
>
> ```bash
> podman unshare chown -R 33:33 ./data ./logs
> # Verify the actual UID/GID against the image's www-data and your subuid/subgid mapping, e.g. via podman unshare id
> ```

**Option 2: PHP built-in server**

```bash
php -S 0.0.0.0:8080 -t public/
```

The service listens on `http://localhost:8080` after startup.

---

## 7. First Boot and Auto-Initialization

On first boot the system automatically performs the following initialization:

1. **Create tables**: creates all tables (permissions, roles, mapping, users, API tokens, etc.) when `DB_AUTO_MIGRATE=true`.
2. **Seed data**: writes built-in permissions, implied rules, and the built-in system roles `super_admin` and `viewer`.
3. **Root admin account**: reads `ADMIN_USER` (default `root`) and `ADMIN_PASSWORD` from `app.env` and creates a `super_admin` account with full permissions.
4. **Build mode seed value**: reads `BUILD_MODE` (the template preset is `jenkins,gitlab_ci,gitea_ci`; when the key is unset the legacy `both` default is used, equivalent to `jenkins,gitlab_ci`).

> When `ADMIN_PASSWORD` is not set, it is treated as first-time initialization and no admin account is created; set the password in `app.env` before logging in.

---

## 8. Log In to the Admin Panel

Open `http://localhost:8080/admin` and log in with `ADMIN_USER` / `ADMIN_PASSWORD` from `app.env`.

- Switch the UI language (Chinese / English) at the top right.
- Change your password under "User Management → Change Password".
- Admin authentication is validated against the database first; the `app.env` password only serves as a fallback when the `ci_admin_users` table is empty (first deployment). **There is intentionally no self-service "forgot password" feature**: resetting a password is a high-risk, high-impact event that must be performed by an administrator in person, with an audit trail, so no online recovery entry is exposed. To recover a forgotten password, use an offline patch — contact the author to obtain it.

The admin panel sidebar contains the following modules:

| Module | Description |
|---|---|
| Monitor | Data overview and service status |
| Mapping | Job ↔ Git ↔ Harbor mapping configuration |
| Security Audit | SAST / secret / dependency vulnerability scan results and write-back records |
| Build Records | Pull records (CI pipelines) and push records (Custom_Push reports); shown per `ci.build-records` permission (with pull/push sub-permissions) |
| Platform Versions | API versions of each connected platform |
| Build Mode | Read-only summary of the enabled CI providers (jenkins / gitlab_ci / gitea_ci / github_actions); the actual **Enable CI** switches live under Platform Management → Platform Connections |
| User Management | User list, role management, change password |
| Permission Management | Permission list, permission registration, implied rules |
| API Management | Create / edit scopes / revoke / delete API tokens (visible to `super_admin` only) |
| Operation Log | Admin operation audit log (paginated + filterable, permission `ci.operation-logs`) |
| Deploy Log | CD-side deployment record audit (paginated + filterable, permission `ci.deploy-logs`) |
| API Access Log | API token invocation audit (paginated + filterable, permission `ci.api-logs`) |
| System Configuration | Platform Management (sanitized access status + OIDC/SSO config, permission `ci.platform-config`); System Setup (flat rows for stale tag cleanup, build-log tag backfill, image keyword and API access log settings, permission `ci.platform-config`; System Info with version/environment/schema/display timezone, permission `ci.system`; System Setup page permission `ci.system-setup` (super-admin-only, implies only its parent menu permission `ci.settings`); the four flat settings rows require `ci.platform-config` and System Info requires `ci.system`); Data Management (tables, sync schema, backup and write-back queue panel, permission `ci.system`, write actions `super_admin` only) |

### 8.1 External LDAP / AD Logins (Optional)

Besides built-in accounts, the system can validate logins against a corporate LDAP / Active Directory server (since v2.6.3). When enabled, the login order is: **local `ci_admin_users` → LDAP → `app.env` fallback**.

- **Prerequisite**: PHP must have the `ldap` extension enabled (`extension=ldap` in `php.ini`). If it is missing, the LDAP provider is skipped automatically and local account logins keep working unchanged.
- **Two connection modes (pick one)**:
  - *Search mode* (typical for AD): set `LDAP_BIND_DN` + `LDAP_BIND_PASSWORD` + `LDAP_BASE_DN` + `LDAP_USER_FILTER`. The service binds with the service account first, searches for the user's DN using the filter, then validates the user's own password against that DN.
  - *Direct bind mode*: set `LDAP_USER_DN_PATTERN`, e.g. `uid=%s,ou=users,dc=example,dc=com`. No directory search is performed — the DN is built from the pattern and validated directly. Best for well-structured directory layouts.
- **Transport security (pick one)**: `LDAP_USE_TLS=true` upgrades the plaintext connection to TLS (STARTTLS) after connecting on the default port 389; `LDAP_USES_LDAPS=true` connects over `ldaps://` instead (typically port 636).
  - ⚠️ **LDAPS with a self-signed certificate**: the PHP OpenLDAP client defaults to `TLS_REQCERT=demand`, requiring the server certificate to verify against a trusted CA. Containers / bare-metal setups ship **without any CA trust configuration**, so LDAPS against a self-signed certificate fails the TLS handshake (reported as `ldap_connect_failed`, easily misdiagnosed as a network problem). Pick one fix:
    1. Inject the CA cert path into the runtime environment: `LDAPTLS_CACERT=/path/to/ca.pem` (for Docker, mount the ca.pem into the container and set `LDAPTLS_CACERT` in `config/app.env` — php-fpm runs with `clear_env=no` so it is passed through);
    2. Or add `TLS_CACERT /path/to/ca.pem` to `/etc/ldap/ldap.conf` inside the container (persist it by bind-mounting the file).
    Setting `LDAPTLS_REQCERT=never` skips verification for ad-hoc internal testing but removes man-in-the-middle protection — forbidden in production.
- **Accounts must be pre-bound**: LDAP only proves *who you are*. To sign in, the username you type must already be mapped to your LDAP DN in the `ci_user_identities` table (`provider_type='ldap'`, `provider_uid` = the user DN). Otherwise login is rejected with `auth.ldap_not_bound` — accounts are **never auto-created**. Binding example:

```sql
-- MySQL
INSERT INTO ci_user_identities (username, provider_type, provider_uid, email, bound_at, updated_at)
VALUES ('zhangsan', 'ldap', 'uid=zhangsan,ou=users,dc=example,dc=com', 'zhangsan@example.com', NOW(), NOW());
-- SQLite
INSERT INTO ci_user_identities (username, provider_type, provider_uid, email, bound_at, updated_at)
VALUES ('zhangsan', 'ldap', 'uid=zhangsan,ou=users,dc=example,dc=com', 'zhangsan@example.com', datetime('now'), datetime('now'));
```

  Authorization (role, allowed systems, email, etc.) always follows the matching `ci_admin_users` row — LDAP is only the identity source. After a successful LDAP login the stored email and latest LDAP attributes are refreshed automatically; an account disabled in the admin panel (`status=0`) cannot sign in through LDAP either.
- **Failure semantics**: a failed bind (wrong password / unknown user) is reported as a generic credentials error. If the LDAP server itself is unreachable (connection failure, missing extension, …), login falls through to the `app.env` fallback — the system stays usable.
- **Security**: usernames are escaped before being interpolated into `LDAP_USER_FILTER` / `LDAP_USER_DN_PATTERN`, so it is safe to embed user input in these templates.

Environment variables: see [Appendix A](#appendix-a-environment-variables-reference).

---

## 9. Connect CI Platforms

Devops-Glue integrates CI in two complementary ways, so **theoretically all CI systems are supported**: built-in pull-based (Jenkins / GitLab CI / Gitea Actions / GitHub Actions) and push-based Custom_Push (any CI script can report build results).

> **Since v2.10.0, connection config lives in the DB**: the six platform connections (Jenkins / Git / Harbor) and the OIDC/SSO config are maintained on the admin "System Configuration → Platform Management" page — the upper part is **Platform Connections** (addresses and credentials for the six platforms), the card below is **OIDC / SSO Config** (issuer, id_token TTL, client whitelist). Plaintext token/password/secret are never shown, only "configured"; leave a field empty to keep its current value. When upgrading from an older version, re-enter the old env values on this page or import them once with `php cli/migrate-platform-connections.php` / `php cli/migrate-oidc.php` — the app does not read those env keys at runtime; sensitive fields are stored encrypted with `DATA_ENC_KEY` (see [Appendix A](#appendix-a-environment-variables-reference)). The signing private key stays in env / files.

**Jenkins**: on "System Configuration → Platform Management → Platform Connections", fill in the Jenkins row's **URL / username / token** (username defaults to `admin`; the token is the API Token generated in Jenkins's personal settings, not the login password).

**GitLab CI** — reuses the GitLab platform configuration (see next step).

After configuration, verify the connection on the "Monitor" page.

---

## 10. Connect Git Platforms

On "System Configuration → Platform Management → Platform Connections", fill in the **URL and token** for GitLab / GitHub / Gitee / Gitea as needed (GitHub / Gitee SaaS addresses are pre-filled with defaults; change them to your own host for self-hosted instances). Each platform token only needs common permissions: "read repositories, list branches, write back commit status".

- The system auto-detects the platform from repository URL keywords; self-hosted GitLab/Gitea domains often lack platform keywords and fall back to `DEFAULT_GIT_PLATFORM`, so it is recommended to set the fallback platform explicitly in `config/app.env`.
- To integrate a non-built-in platform, see [Appendix D](#appendix-d-custom-git-platform-integration).

---

## 11. Connect the Image Registry

The image registry is either Harbor (default) or a standard OCI registry (`registry:2`); the two are not used side by side.

On "System Configuration → Platform Management → Platform Connections", the image-registry row ("🐳 镜像仓库") carries a **Registry Type** selector (`registry_type`) plus **URL / username / password** (username defaults to `admin`; for a Harbor robot account use `robot$xxx` + its secret).

| `registry_type` | Registry | Vulnerability scanning | Robot accounts |
|---|---|---|---|
| `harbor` (default) | Harbor | Supported; scan reports are read by `scan-sync` | Supported as described below |
| `registry` | Standard OCI Distribution (`registry:2`) | Not available | No robot-account concept; use HTTP Basic credentials |

One type per deployment; the two are not used side by side. With `registry:2`, scanning is unavailable and the version probe does not call Harbor endpoints (the health check probes `/v2/` instead). Switching from Harbor to `registry:2` migrates the connection row and **keeps** the saved username/password (so switching back does not produce a 401); clear the username/password manually if you want anonymous pulls.

The image registry is used to associate build artifacts (image repositories); with Harbor it also triggers image scans in the security audit.

> **About robot accounts:** Devops-Glue calls the Harbor REST API via HTTP Basic Auth, so the account must be usable for the REST API:
>
> | Harbor version | Can a robot account call the REST API? |
> |---|---|
> | v1.x / v2.0.x / v2.1.x | ❌ No. The robot token is a JWT (legacy) and only works with Docker/Helm CLI |
> | v2.2.0+ | ✅ Yes. The robot account uses a secret, so Basic Auth works against the REST API |
>
> - **Harbor ≥ 2.2.0**: the username may be `robot$xxx`, with the password set to the secret shown when creating the robot account.
> - **Harbor < 2.2.0**: use a **normal account** (username/password).
>
> The admin "Platform API Version" page detects the concrete Harbor version in real time and clearly shows whether robot accounts are supported.

---

## 12. Configure Build Mode

In "System Configuration → Platform Management → Platform Connections", tick **Enable CI** on each configured platform row (Jenkins / GitLab / Gitea / GitHub). The "Build Mode" page is a read-only summary of the enabled providers plus the independent Custom_Push switch.

- `jenkins`: Jenkins
- `gitlab_ci`: GitLab CI
- `gitea_ci`: Gitea Actions
- `github_actions`: GitHub Actions

The stored value is a comma-separated set in the database (e.g. `jenkins,gitlab_ci,gitea_ci,github_actions`). `BUILD_MODE` in `app.env` is only a first-boot seed; afterwards the admin panel is authoritative. The legacy single value `both` is mapped to `jenkins,gitlab_ci` on read.

### How `BUILD_MODE` splits internally

On first boot, `BUILD_MODE` from `app.env` is written into `ci_app_settings` as two separate keys:

| DB key | Stores | What goes here |
|---|---|---|
| `build_mode` | Comma-separated standalone CI providers | `jenkins` only (independent CI, not tied to any Git platform) |
| `git_ci_enabled` | Comma-separated **Git platform names** | `gitlab`, `gitea`, `github` — corresponding to `gitlab_ci`, `gitea_ci`, `github_actions` |

The split is driven by `GIT_PLATFORM_CI_CAPABILITIES`:

```
gitlab_ci → gitlab
gitea_ci  → gitea
github_actions → github
```

Jenkins stays in `build_mode` because it has no Git-platform mapping. At read time, `mergeBuildModes()` concatenates both sides back into the full provider set — the split is transparent to all callers.

**Example:** `BUILD_MODE=jenkins,gitlab_ci,gitea_ci,github_actions` → writes:
- `build_mode = 'jenkins'`
- `git_ci_enabled = 'gitlab,gitea,github'`

`BUILD_MODE=jenkins,gitlab_ci,gitea_ci` → writes:
- `build_mode = 'jenkins'`
- `git_ci_enabled = 'gitlab,gitea'`

After first boot, use the per-platform **Enable CI** checkboxes on the Platform Connections page to maintain both keys — the "Build Mode" page only displays the pull-provider result, and the Custom_Push switch remains independent. `BUILD_MODE` in `app.env` is ignored.

### Gitea Actions prerequisites

`gitea_ci` uses **Gitea Actions** as the CI backend. To run a Gitea-hosted project end-to-end (trigger → pipeline/logs → artifact tag), the following are required:

- **Workflow file**: the repository must contain a workflow with a `workflow_dispatch` trigger (e.g. `.gitea/workflows/build.yml`) for manual triggering. Without it, `trigger` returns a "workflow required" message; `push`-triggered workflows still run and are read back normally.
- **Runner available**: the Gitea server must have Actions enabled (`[actions] ENABLED=true`) and at least one runner online.
- **Push image to Harbor**: Gitea Actions exposes no "artifact tag" API. The build-artifact tag association into `ci_pipeline_artifacts` uses the **write-back flow** — identical to Jenkins / GitLab CI. The workflow must push its image to the registry, then call `POST /api/build/{owner/repo}/scan-sync` with `{ "tag", "pipeline_iid", "sha" }` (`pipeline_iid`/`sha` supplied together; when omitted, Glue falls back to the latest run, and an omitted `tag` means the first tag in the registry's tag list — most recently pushed for Harbor, order not defined for `registry:2`, so supply it explicitly). For a `registry:2` connection, call `POST /api/build/{owner/repo}/registry-sync` instead.
- **`registry_repository` configured**: the mapping must set `registry_repository` to a path of at least two segments (e.g. `team/project/image`), with no scheme, host or port; otherwise the write-back endpoint returns 400.

### GitHub Actions prerequisites

`github_actions` uses **GitHub Actions** as the CI backend. To run a GitHub-hosted project end-to-end (trigger → pipeline/logs → artifact tag), the following are required:

- **Workflow file**: the repository must contain a workflow with a `workflow_dispatch` trigger (e.g. `.github/workflows/build.yml`) for manual triggering. Without it, `trigger` returns a "workflow required" message; `push`-triggered workflows still run and are read back normally.
- **Runner available**: at least one runner must be online. **Critical note for internal-network deployments** (Harbor not reachable from the public Internet):
  - GitHub-hosted runners (Ubuntu / Windows / macOS on github.com) run on public cloud VMs and **cannot reach internal Harbor** — image push will fail.
  - The solution is **GitHub Actions self-hosted runner**: install the `actions-runner` binary on any internal machine (VM / K8s pod / bare metal). The runner connects outbound to github.com on HTTPS 443 to pull jobs — no inbound hole needed on the internal firewall. The runner itself runs inside the internal network, so `docker login harbor.internal && docker push harbor.internal/project/repo:tag` works exactly the same as a Jenkins or GitLab runner.
  - Self-hosted runners are registered at the repo, organization, or enterprise level. Use workflow labels to route jobs: `runs-on: [self-hosted, linux, x64]`.
  - A single internal machine **cannot** act as a shared runner binary across GitHub / GitLab / Gitea simultaneously (each platform has its own runner protocol and binary). However, the same machine can run **all three** as separate processes — `actions-runner`, `gitlab-runner`, and `act_runner` are independent binaries with independent registrations. Docker daemon, image cache, and login credentials are shared.
- **Push image to Harbor**: identical write-back flow as Jenkins / GitLab CI / Gitea Actions / GitHub Actions. After the workflow pushes its image to the registry, call `POST /api/build/{owner/repo}/scan-sync` with `{ "tag", "pipeline_iid", "sha" }`; for a `registry:2` connection call `POST /api/build/{owner/repo}/registry-sync` instead.
- **`registry_repository` configured**: the mapping must set `registry_repository` to a path of at least two segments (e.g. `team/project/image`), with no scheme, host or port; otherwise the write-back endpoint returns 400.

### Pull-based CI vs Push-based CI

Devops-Glue supports two orthogonal CI paradigms:

- **Pull-based CI**: controlled by the enabled CI source set (`jenkins` / `gitlab_ci` / `gitea_ci` / `github_actions`). Devops-Glue actively queries Jenkins / GitLab CI / Gitea Actions / GitHub Actions to pull build status, logs, and image tags.
- **Push-based CI**: controlled by the independent boolean switch `custom_push_enabled`. Users trigger builds in their own CI scripts and push build status, log URLs, and image tags back to Devops-Glue. Devops-Glue only stores build metadata and log URL pointers — it **does not participate in build execution** and **does not store log content**.

The two are independent and can be enabled simultaneously (e.g. `jenkins + custom_push`).

> **Semantics note:** Push-based CI reuses the `/api/build/{path}/trigger` endpoint, but the endpoint's exact meaning is determined by the mapping's `build_provider` — a given `{path}` is bound to exactly one provider at a time, so the scenarios never conflict:
>
> | `build_provider` | `/trigger` semantics | Data direction |
> |---|---|---|
> | `jenkins` | Devops-Glue actively calls Jenkins to trigger a build | Outbound (Devops-Glue → Jenkins) |
> | `gitlab_ci` | Devops-Glue actively calls GitLab to trigger a pipeline | Outbound (Devops-Glue → GitLab) |
> | `custom_push` | User CI reports the **build result** (not a build trigger) | Inbound (CI → Devops-Glue) |
>
> The push-based flow uses a single endpoint: `report` (write the terminal build result + image tag, needs `build.report` scope).

### Image-tag association, log fallback, and backfill

The "Image Tag" column of pull records is determined in this order:

1. **Primary source (registry write-back)**: after the artifact is pushed to the registry, the write-back success (`ci_security_checks` rows where `check_type` is `harbor-scan` or `registry-sync` and `writeback_status='success'`) yields `sha→tag` directly.
2. **Log fallback (log-derived tag)**: when the primary source misses, Devops-Glue fetches the build log and extracts the tag by the configured **log keyword** + this project's `registry_repository` path (`repo:tag` or `-t/--tag`), **preferring the tag whose trailing number equals the current build number** (to avoid picking the previous build's tag). The result is cached in `ci_build_tag_cache` (`source='log'`) so subsequent lists hit the cache without re-fetching logs.

The related settings live on the **System Configuration → System Setup** page:

- **Log keyword** (`tag_log_keyword`): the keyword used to identify a successful push and locate the tag, default `digest|Writing manifest`; supports `|`-separated multiple keywords (e.g. `digest|pushed`), any hit counts as a push log; empty means no keyword filtering.
- **Enable stale-tag cleanup** (`stale_tag_cleanup_enabled`): periodically removes tags from `ci_pipeline_artifacts` that no longer exist in Harbor (Harbor is the source of truth; an unreachable/unconfigured Harbor is skipped safely — never a wrong delete).
- **Image-tag log backfill** (`backfill_tag_enabled`): periodically promotes log-derived tags into the canonical `ci_pipeline_artifacts` — **only after Harbor explicitly confirms the tag exists**, and only filling gaps where no tag exists yet; it never overwrites the authoritative scan-sync result. Off by default.

Both cron jobs are driven by the worker container's supervisord sleep-loop (no system cron needed); their intervals are overridable via the root `app.env` vars `TAG_CLEANUP_INTERVAL` (default 3600s) / `TAG_BACKFILL_INTERVAL` (default 1800s). **On bare metal** (no supervisord), schedule the two CLIs with system cron instead — see the "Bare-metal Deployment" section in the architecture doc.

Both settings rows also expose **▶ Run now** buttons so you can run either job immediately without waiting for the next cycle (handy on deployments without cron or CLI access). They call `POST /api/admin/tag_cleanup` / `POST /api/admin/tag_backfill`, which use the exact same `PipelineTagService` path and safety invariants as the CLIs: the run is refused when the matching switch is off or Harbor is unconfigured (the button is greyed out too), and rows with an unreachable Harbor or incomplete info are always skipped. The run is idempotent and repeatable; the stats are shown inline and recorded in the operation log (`cleanup_pipeline_tags` / `backfill_pipeline_tags`).

> **Runtime note:** the manual run is a **synchronous long task** (Harbor is probed repository by repository) and the code does its best with `set_time_limit(0)`. If your host (shared hosting / FastCGI) caps a single request in php.ini or at the gateway, the request may be cut short; simply click again in batches — the job is idempotent, so repeats never delete or write wrongly.

> If a record's log-derived tag was parsed incorrectly (e.g. it picked up the previous build's tag), the **↻ Re-parse** button next to that tag force-re-parses it (skips the cache and re-extracts by the current build number).

> **Permission boundary:** "Re-parse / Resolve" (`resolve-tag`) **writes the derived cache table `ci_build_tag_cache`** (not a business main table). API tokens need the `build.write` scope; among admin users, **read-only roles (such as the built-in `viewer`) can also trigger this cache write because they hold `ci.build-records.pull`** — this lets read-only users correct display-only tag parsing. The server derives status from the CI job and does not trust client-supplied values; failed parses skip the write. If you require read-only roles to have zero write access, remove that permission via a custom role.

### Enabling Custom_Push

No code changes needed — works out of the box:

1. On the "Build Mode" page, turn on the **Custom_Push** switch. It is independent of the CI-provider set (the **Enable CI** checkboxes on the Platform Connections page).
2. Register a provider in the `build.custom_providers` array of `config/settings.php`.

Configuration example:

```php
'build' => [
    'custom_providers' => [
        [
            'name'   => 'custom_push',
            'class'  => 'App\\Service\\Build\\CustomPushBuildProvider',
            'config' => [
                'variables' => [
                    'env'       => ['type' => 'choice', 'choices' => ['dev', 'staging', 'prod'], 'description' => 'Target environment for the built image (optional)', 'required' => false],
                ],
            ],
        ],
    ],
],
```

- `CustomPushBuildProvider` implements `BuildProviderInterface` and is auto-discovered and registered on startup.
- `variables` defines the custom variables allowed in reports; extra JSON keys outside the control fields are stored in `variables_json`.
- Build records are stored in the new `ci_custom_builds` table with `(job_name, pipeline_iid)` as the unique key; `pipeline_iid` must be an integer.
- Duplicate reports with the same `(job_name, pipeline_iid)` overwrite (UPDATE) the existing record.

### Reporting flow (single report)

Push-based CI reports the build result in **one call** — the terminal status and (on success) the image tag are written together:

| Endpoint | When | Required fields |
|---|---|---|
| `POST /api/build/{path}/report` | After the build (and image artifact) completes | `pipeline_iid` + `status` + `finished_at` |

> **Required pillars (missing any of them → 400):**
> - `pipeline_iid`: the correlation key, hard-validated (400 if missing).
> - `status`: the terminal build result (`success` / `failed` / `aborted`), hard-validated (400 if missing or not terminal).
> - `finished_at`: the build completion time, hard-validated (400 if missing).
> - `tag`: the image tag — required when `status=success`, hard-validated (400 if missing on success).

`{path}` may be either the mapping's `job_name` or `current_path`; both normalize to `job_name` (the mapping primary key). All JSON keys use lowercase snake_case. See [Push-name normalization](#push-name-normalization) for the keying rule.

#### `POST /api/build/{path}/report` — Report terminal result

Called after the build completes (or is aborted); writes the terminal state directly (no `pending`/`running` intermediate states). Requires an API token with the `build.report` scope.

| Field | Required | Type / values | Description |
|---|---|---|---|
| `pipeline_iid` | ✅ | integer | Pipeline ID; combined with `job_name` it forms the unique key |
| `status` | ✅ | `success` / `failed` / `aborted` | Terminal build result |
| `finished_at` | ✅ | timestamp string | Build completion time |
| `started_at` | | timestamp string | Start time (optional) |
| `ref` | | string | branch or ref |
| `sha` | | string | commit SHA |
| `exit_code` | | int | Exit code |
| `log_url` | | URL | Log URL pointer — only the link is stored; content is fetched live through the server-side proxy (the host must be in `CUSTOM_PUSH_LOG_ALLOWED_HOSTS`) |
| `web_url` | | URL | Pipeline web entry |
| `tag` | ✅ (success) | string | Image tag — required when `status=success`; written to `ci_pipeline_artifacts` |
| `registry_repository` | — | string | Registry repository — resolved from `job_git_map` (body value ignored); must be a path of at least two segments with no scheme, host or port; both repo and `tag` verified to actually exist in the registry on report (400 if either missing) |
| (custom variables) | | — | Any other JSON keys are stored in `variables_json` (e.g. `env`) |

> **Tag write semantics:** when `status=success`, `tag` and a resolvable `registry_repository` are mandatory, and `ci_pipeline_artifacts` is written (`provider`, `project_id`, `pipeline_iid`, `project_key`, `repository`, `tag`, `status`), read by the deployment (CD) layer. Non-successful builds never write a tag, so the deployment system never picks up a failed build's tag.

### Push-name normalization

`custom_push` uses the mapping's **`job_name` (the mapping primary key — the stable identity across `build_provider` switches) as the canonical local record key**. Whichever name the user CI pushes, the backend normalizes it to `job_name`:

| Pushed `{path}` | Stored key (`ci_custom_builds.job_name`) |
|---|---|
| `job_name` (recommended) | `job_name` |
| `current_path` | `job_name` (normalized) |

- Pushing `job_name` and pushing `current_path` land on the **same record**, so Jenkins naming differences don't produce two split records.
- `ci_pipeline_artifacts.project_key` (the deployment layer's delivery source) is also written to the normalized `job_name`, keeping it consistent with `ci_custom_builds.job_name`.
- **Why not use `current_path` as the key**: when converting Jenkins to custom_push, `job_name != current_path`; keying on `current_path` would split the same project into `java/registry` and `tools/registry` when it is later switched back to Jenkins.
- If the mapping's `job_name` is empty (normally impossible — it's the primary key), it falls back to `current_path`.

#### Converting Jenkins to custom_push

Converting a Jenkins mapping (`build_provider=jenkins`) to custom_push (`build_provider=custom_push`) is supported. **Keep `job_name` unchanged** (it's the mapping primary key and the identity anchor when switching back to Jenkins); you only need to:

1. Change `build_provider` to `custom_push`;
2. Confirm no other `custom_push` mapping exists for that Git project, to avoid duplicates.

Do not rewrite `job_name` to match `current_path` — that breaks identity continuity when switching back to Jenkins; backend normalization already ensures pushes with `current_path` land under `job_name`.

### Reporting example

```bash
BASE="http://localhost:8080/api/build/tools/runner-ci"
TOKEN="<API token with build.report scope>"

# Report the terminal result (and image tag) in one call
curl --max-time 60 --connect-timeout 10 -X POST "$BASE/report" \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"pipeline_iid": 12345, "status": "success", "finished_at": "2026-08-18 18:05:30", "started_at": "2026-08-18 18:00:00", "ref": "master", "sha": "a3f8c1d2", "exit_code": 0, "tag": "master-a3f8c1d2", "env": "staging"}'
```

**Python (`requests`)**

```python
import requests

BASE = "http://localhost:8080/api/build/tools/runner-ci"
TOKEN = "<API token with build.report scope>"

resp = requests.post(
    f"{BASE}/report",
    headers={"Authorization": f"Bearer {TOKEN}", "Content-Type": "application/json"},
    json={
        "pipeline_iid": 12345,
        "status": "success",
        "finished_at": "2026-08-18 18:05:30",
        "started_at": "2026-08-18 18:00:00",
        "ref": "master",
        "sha": "a3f8c1d2",
        "exit_code": 0,
        "tag": "master-a3f8c1d2",
        "env": "staging",
    },
)
resp.raise_for_status()  # raises on non-2xx
print(resp.json())
```

**Java (JDK 11+ `java.net.http`, no third-party deps)**

```java
import java.net.URI;
import java.net.http.HttpClient;
import java.net.http.HttpRequest;
import java.net.http.HttpResponse;

public class ReportBuild {
    public static void main(String[] args) throws Exception {
        String base  = "http://localhost:8080/api/build/tools/runner-ci";
        String token = "<API token with build.report scope>";
        // text block requires JDK 15+; on JDK 11 use string concatenation
        String payload = """
            {
              "pipeline_iid": 12345,
              "status": "success",
              "finished_at": "2026-08-18 18:05:30",
              "started_at": "2026-08-18 18:00:00",
              "ref": "master",
              "sha": "a3f8c1d2",
              "exit_code": 0,
              "tag": "master-a3f8c1d2",
              "env": "staging"
            }
            """;

        HttpRequest request = HttpRequest.newBuilder()
            .uri(URI.create(base + "/report"))
            .header("Authorization", "Bearer " + token)
            .header("Content-Type", "application/json")
            .POST(HttpRequest.BodyPublishers.ofString(payload))
            .build();

        HttpResponse<String> response = HttpClient.newHttpClient()
            .send(request, HttpResponse.BodyHandlers.ofString());

        System.out.println(response.statusCode());
        System.out.println(response.body());
    }
}
```

**Go (`net/http`)**

```go
package main

import (
    "bytes"
    "encoding/json"
    "fmt"
    "net/http"
)

func main() {
    base  := "http://localhost:8080/api/build/tools/runner-ci"
    token := "<API token with build.report scope>"

    payload, _ := json.Marshal(map[string]any{ // any requires Go 1.18+
        "pipeline_iid": 12345,
        "status":       "success",
        "finished_at":  "2026-08-18 18:05:30",
        "started_at":   "2026-08-18 18:00:00",
        "ref":          "master",
        "sha":          "a3f8c1d2",
        "exit_code":    0,
        "tag":          "master-a3f8c1d2",
        "env":          "staging",
    })

    req, _ := http.NewRequest("POST", base+"/report", bytes.NewReader(payload))
    req.Header.Set("Authorization", "Bearer "+token)
    req.Header.Set("Content-Type", "application/json")

    resp, err := http.DefaultClient.Do(req)
    if err != nil {
        panic(err)
    }
    defer resp.Body.Close()

    fmt.Println(resp.StatusCode)
}
```

**Drone CI (`.drone.yml` embedded report)**

```yaml
kind: pipeline
type: docker
name: build

steps:
  - name: build
    image: golang
    commands:
      - go build ./...
      - go test ./...

  - name: report
    image: curlimages/curl
    when:
      status: [success, failure]   # report on failure too
    environment:
      TOKEN:
        from_secret: glue_token
      BASE: http://glue:8080/api/build/tools/runner-ci
    commands:
      - |
        STATUS="success"; [ "$DRONE_BUILD_STATUS" = "failure" ] && STATUS="failed"
        curl --max-time 60 --connect-timeout 10 -X POST "$BASE/report" \
          -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
          -d "{\"pipeline_iid\": $DRONE_BUILD_NUMBER, \"status\": \"$STATUS\", \"finished_at\": \"$(date '+%Y-%m-%d %H:%M:%S')\", \"ref\": \"$DRONE_COMMIT_BRANCH\", \"sha\": \"$DRONE_COMMIT_SHA\", \"tag\": \"v1.0.$DRONE_BUILD_NUMBER\"}"
```

- `pipeline_iid` ← `DRONE_BUILD_NUMBER`, `ref` ← `DRONE_COMMIT_BRANCH`, `sha` ← `DRONE_COMMIT_SHA`.
- Map Drone's `failure` status to our `failed`.
- Replace `tag` with the image tag actually pushed to Harbor (example uses `v1.0.$DRONE_BUILD_NUMBER`).

**TeamCity (Command Line build step)**

Add a "Command Line" build step, set `Execute step` to "Even if some of the previous steps failed", with:

```bash
STATUS="success"; [ "%teamcity.build.status%" = "FAILURE" ] && STATUS="failed"
curl --max-time 60 --connect-timeout 10 -X POST "http://glue:8080/api/build/tools/runner-ci/report" \
  -H "Authorization: Bearer %env.GLUE_TOKEN%" \
  -H "Content-Type: application/json" \
  -d "{\"pipeline_iid\": %build.number%, \"status\": \"$STATUS\", \"finished_at\": \"$(date '+%Y-%m-%d %H:%M:%S')\", \"ref\": \"%teamcity.build.branch%\", \"sha\": \"%build.vcs.number%\", \"tag\": \"v1.0.%build.number%\"}"
```

- `pipeline_iid` ← `%build.number%`, `ref` ← `%teamcity.build.branch%`, `sha` ← `%build.vcs.number%`, token via env var `%env.GLUE_TOKEN%`.
- Map TeamCity's `FAILURE` status to our `failed`.
- Replace `tag` with the image tag actually pushed to Harbor.

### Admin Panel and Auto-discovery

- The Custom_Push status card on the "Monitor" page shows ✅ with provider names when configured, or ⚪ "Not configured" when unconfigured.
- After enabling Custom_Push, auto-discovery scans Git platform project lists and generates a `build_provider=custom_push` mapping candidate (initially "pending", requires manual activation) for each project.
- **Restart the service after backend configuration changes.** Front-end assets no longer need a hard refresh as of v2.8.9: nginx serves JS/CSS with `Cache-Control: no-cache` (revalidated on every request, 304 when unchanged) and the URLs carry a `?v={{APP_VERSION}}` version string, so an upgrade picks up the new files automatically. A manual hard refresh (Ctrl+F5) is only needed when the browser cached the old JS during an older release (the 30-day immutable era) and it has not expired yet.

---

## 13. Configure Mapping

Mapping management establishes the three-way Job ↔ Git repository ↔ Harbor image association, which is the core of CI data aggregation.

### Auto-discovery

The system automatically scans enabled CI platforms and adds discovered jobs to the mapping list (initial status is "pending" and requires manual activation):

Only CI sources currently enabled are scanned (jenkins / gitlab_ci / gitea_ci / github_actions, per the **Enable CI** switches on the Platform Connections page).

> **Note:** When multiple CI sources are enabled, the same repository may be discovered under several sources (e.g. Jenkins and Gitea Actions pointing at the same repo). Only one entry stays "active" at a time — the same repository is deduplicated by normalized remote (host + path, port ignored). Activating one entry auto-hides the others for that repository; reverting it to "pending" shows them again. This is expected behavior.

### Manual Mapping

Each job can be configured with the following fields. Only `job_name` is required; others can be omitted and auto-derived by the system.

| Field | Required | Description |
|---|---|---|
| `job_name` | ✅ | Jenkins Job or GitLab CI project full path, e.g. `"java/registry"` |
| `build_provider` | | CI system: `jenkins` (default) / `gitlab_ci` / `custom_push` |
| `git_platform` | | **Strongly recommended** for self-hosted instances. Auto-detected from URL keywords if omitted; self-hosted GitLab/Gitea domains often lack platform keywords and will fall back to `DEFAULT_GIT_PLATFORM`. Values: `gitlab` `gitee` `github` `gitea` or custom name |
| `git_remote` | | Auto-fetched from Jenkins Job SCM config if omitted |
| `project_id` | | GitLab: auto-queried via API if omitted; GitHub/Gitee: fill if known |
| `web_url` | | Project homepage link (display only) |
| `current_path` | | Project path; auto-derived from `git_remote` if omitted |
| `registry_repository` | | Associated registry repository, format `"team/project/image"` (at least two segments; display only) |
| `api_version` | | **Metadata only**; does not affect actual API routing (routes are hardcoded in each Service) |

## 14. Permissions and Roles (RBAC)

Devops-Glue uses data-driven RBAC: permission keys and implied rules are stored in the database and can be managed directly in the admin panel.

### Built-in Roles and Built-in Permissions

- The built-in system roles are `super_admin` (all permissions) and `viewer` (read-only); both **cannot be deleted or renamed**.
- Permissions are divided into "built-in" and "registered": built-in permissions are seeded by the system and **cannot be deleted**; registered permissions are added via "Permission Registration" and **can be deleted**.
- Other roles (e.g. `admin` / `deployer`) are created by the admin in "Role Management" with manually selected permissions.

### Create Roles and Assign Permissions

1. Go to "User Management → Role Management", create a new role and name it.
2. In the permission tree, check the permissions this role may access.
3. Create users and assign roles under "User Management → User List".

### Permission Registration

When a new CD menu/module needs a new permission key, no code change is required — register the permission key directly under "Permission Management → Permission Registration" (optionally specify a parent key for hierarchy display). It then becomes selectable in role editing. The permission list shows the type (built-in / registered) and registration time.

### Implied Rules

Implied rules define automatic permission inheritance (child → parent direction). For example, the rule `cd.bot → cd.notification-manage` means checking `cd.bot` automatically also grants `cd.notification-manage`, so the corresponding menu displays correctly.

- Built-in implied rules are seeded by the system and **cannot be deleted**.
- Rules added by users via "Permission Management → Implied Rules" **can be deleted**.

---

## 15. Create API Tokens

API tokens are used by third-party services (especially Devops-Glue CD) or scripts to call the API. They are independent of the RBAC login system and directly carry interface permissions (scopes).

Go to "API Management" (requires the relevant permission) and choose the required scopes when creating a token:

| Scope | Description |
|---|---|
| `main` | Read-only: job list, mapping, Git platforms, Git discovery |
| `git` | Read-only: Git branches / tags (`/api/git/*`, usable as build-ref candidates) |
| `registry.read` | Read-only: image-registry projects / repositories / tags; also all `/api/registry/*` endpoints for **both** registry types (`harbor` / `registry:2`). Included in the CD service credential by default |
| `harbor.scan` | Trigger Harbor image scans |
| `build.read` | Read-only: build pipelines / logs / branches |
| `build.write` | Write: trigger / retry / cancel builds |
| `build.report` | Report: scan-sync / registry-sync / commit-status / report |
| `rbac.user.write` | CD service-account management: create/read/update/delete users and list roles via `/api/rbac/*` |

> **Note:**
> - The token is shown in plaintext only once at creation; save it immediately.
> - **Scopes can be edited at any time**: click "✏️ Edit Scopes" on the token's row under "API Management", tick the new permission set and save. Only **metadata** changes — the plaintext token and its digest stay the same, **no token replacement is needed** (deployed scripts / CD keep working), and the **next request** is checked against the new scopes. That makes it the right tool for temporarily granting `build.report` writeback or withdrawing write permissions you no longer need. Unlike *revoke*, editing never invalidates the token; use *revoke* to stop it completely.
> - Every scope must come from the table above and at least one must stay selected: unknown values or an empty selection are both rejected (unlike creation, which silently ignores invalid keys) so a mis-tick can never silently widen or narrow access. Each edit is recorded in the operation log as `update_api_token_scopes`.
> - `/api/admin/*` management endpoints always reject API tokens; interactive logins are authorized by their own permissions (only specific entries such as API Management, integrated services, and backup are restricted to `super_admin`).
> - Do **not** create the Devops-Glue CD service token manually: enabling "CD deployment service" under "API Management → 🔌 Integrated services" issues it automatically (see section 16); the token then shows up in the token list below. Disabling that integrated service only **disables (freezes, does not burn)** it, and enabling again **restores the very same token** (CD needs no change) — to burn / rotate it, revoke or delete that token.

---

## 16. Connect Devops-Glue CD

### 16.1 Enable "CD deployment service" in this platform (required)

CD shares the same database with this platform, but **whether it creates tables and serves is decided by the `ci_integrated_services` contract table** (this platform is the only writer; CD consumes it read-only through the contract endpoint). When not enabled, CD creates no tables and rejects login and every request with 503.

> Since v2.9.0 CD may instead self-check that contract through the narrow endpoint `GET /api/integration/services/cd` (no direct read of the shared database — see 16.3); both channels read the same data.

Entry point: "API Management → 🔌 Integrated services" (the card sits above the token list). That page is **super_admin only** (the status endpoint requires the `ci.system` permission; enabling/disabling is **super_admin only**).

**Enablement flow:**

1. Tick the **Enable** checkbox on the right of the card and confirm. In **one transaction** the platform:
   - writes `enabled=1` to `ci_integrated_services`;
   - captures the provision mode from this platform **current** migration mode (`DB_AUTO_MIGRATE`) — it is sampled only at enable time and does **not** change when you switch migration mode later:
     - `auto` (automatic schema mode): CD is authorized to **create/upgrade its tables automatically** in the shared database, for both MySQL and SQLite;
     - `manual` (manual schema mode): CD **never creates tables** and only accepts pre-created tables — import CD's bundled `database/init_mysql.sql` first, then enable;
   - auto-issues a service token restricted to the scopes `build.read`, `build.write`, `git`, `rbac.user.write`, `registry.read` (no access to any management endpoint).
     - `git` is read-only and lets CD fetch branches / tags as build refs (`/api/git/{path}/refs`).
     - `registry.read` is read-only: CD uses it to query image-registry projects / repositories / tags, and the contract endpoint delivers `registry_url` / `registry_type` on that basis. Without it CD cannot obtain the image registry address by default.
     - Credentials issued before v2.11.4 lack `registry.read`: the **first bootstrap after upgrading heals them automatically** (union only, digest and plaintext untouched, so CD's `CI_API_TOKEN` needs no replacement).
     - Credentials issued by v2.8.x lack `git`: after upgrading to v2.9.0 the **first bootstrap heals them automatically** (union only, digest and plaintext untouched, so CD's `CI_API_TOKEN` needs no replacement). No need to disable and re-enable the integrated service.
2. The plaintext token in the popup is shown **only once** (only its SHA-256 digest is stored); copy it somewhere safe immediately.
3. Put the token into CD's `app.env` as described in section 16.2, then start CD.
4. On CD's first connection to the shared database: under `auto` it creates/migrates tables and starts serving; under `manual` it starts serving only after verifying all 14 CD tables exist, otherwise it returns 503 with an import hint.

**Disabling (freezing) and credential rotation:**

- Unticking **Enable** (and confirming) makes CD immediately reject all requests and **disables** the bound service token (`api_tokens.enabled=0`) in the same transaction;
- **Disabled ≠ burned**: the credential record, its sha256 digest and the contract row's `api_token_id` are all kept (**no CD table or data is ever deleted**);
- **Enabling again restores the very same token**: the platform simply re-activates it (`enabled=1`, digest untouched), so the original plaintext keeps working and CD's `CI_API_TOKEN` **needs no change** (the card shows "credential frozen with the service: re-enabling restores the same token", and the confirm dialog says "♻ restore" instead of popping a plaintext box);
- ticking an already-ticked checkbox cannot double-fire (it is already ticked); calling the enable endpoint again returns 409 — but only while the row is enabled **with a valid credential**;
- **To burn / rotate the credential**: ⛔ revoke or 🗑 delete that row in the token list first (revoke / delete = burn, so the platform never treats it as a restorable frozen credential), then tick **Enable** — that takes the **re-issue** path (a new credential is issued and re-bound to the same contract row in one transaction, response `reissued=true`); finish by updating CD's `CI_API_TOKEN` as described in 16.2;
- **A credential that was revoked / deleted on its own is self-recoverable (re-issue)**: the card turns red ("⚠️ Enabled, credential dead") and the checkbox falls back to unticked — **ticking Enable again re-issues a new credential in the same transaction** (re-bound to the same contract row, the old one retired), no disable step required; then update CD's plaintext token.

### 16.2 Configure CD connection settings

Configure the connection to this system in Devops-Glue CD's `app.env`. Choose **one** authentication method:

**Recommended — integrated service token** (the one auto-issued by the enablement wizard in 16.1):

```ini
CI_API_URL=http://devops-glue      # Address of this system
CI_API_TOKEN=dg_xxx                # Token shown once by the enablement wizard
```

> The two methods are mutually exclusive — do not configure both.

If sharing the same database with CD, point CD's `DB_HOST` to the same MySQL instance.

### 16.3 CD's authorization self-check (narrow HTTP endpoint instead of reading the shared database)

CD must know whether it is authorized and with which provisioning mode. The old mechanism read the shared contract table directly (now named `ci_integrated_services`), which ties CD to CI's schema (a CI table change can break CD, and a split deployment would break it outright). Since v2.9.0 there is a narrow endpoint:

```bash
curl -H "Authorization: Bearer $CI_API_TOKEN" \
  http://devops-glue/api/integration/services/cd
```

```json
{ "service": "cd", "enabled": true, "provision": "auto", "token_active": true, "updated_at": "2026-10-14 10:00:00" }
```

- `200` + `enabled=false` = **not enabled** (no contract row, or `enabled=0`) → CD must refuse to serve and perform zero DDL; `provision` is normalized to `auto` there for log wording only and **must not** be used to create tables;
- `200` + `enabled=true` + `provision=auto` = authorized to **create tables / backfill columns automatically**; `provision=manual` = DDL forbidden, operator-provisioned tables only;
- **`404` is strictly different from "not enabled"**: a mistyped service name is a configuration error and must not be read as not-enabled (otherwise the typo silently degrades into "always not enabled");
- `token_active` is advisory only (it tells you whether the contract's credential is dead) and must **never** be a gate condition;
- Requires the `build.read` scope (already included in CD's service credential — nothing to tick);
- **Upgrade compatibility**: a v2.8.x CI has no such endpoint; on 404/405 or a network error CD should fall back to the old mechanism (read the contract table directly) and must **never** treat "endpoint unavailable" as "not enabled".

```bash
# Legacy mechanism (still supported, but ties CD to the shared schema)
mysql -h <db> -e "SELECT enabled, provision FROM <db>.ci_integrated_services WHERE service_name='cd'"
```

---

## 17. Verify Everything Works

After completing the above steps in order, verify the system is usable:

- [ ] The admin panel accepts logins (`http://localhost:8080/admin`).
- [ ] "Monitor" shows CI / Git / Harbor services connected.
- [ ] "Build Mode" is set to the expected mode.
- [ ] "Mapping" auto-discovers and enables the target jobs.
- [ ] Roles / users / permissions match your team's needs.
- [ ] An API token has been issued for the CD service.
- [ ] The interactive API docs are reachable: `http://localhost:8080/api/docs` (requires login).
- [ ] (Optional) Run the API smoke test after providing the password via an environment variable — PowerShell: `$env:TEST_LOGIN_PASS='admin-password'; php tests/smoke_test.php http://localhost:8080` (override the username with `TEST_LOGIN_USER`, default `root`; the script exits if the password is unset).

---

## Appendix A: Environment Variables Reference

Copy `config/app.env.example` to `config/app.env` and fill in your real values. Loading priority: `app.env.local` > real environment variables (Docker `env_file` / shell export) > `app.env.{APP_ENV}` > `app.env`; variables load at process start, so restart the service after editing (loading logic in `src/Support/EnvFileLoader.php`).

> **Since v2.10.0**: the Jenkins / Git / Harbor connections and the OIDC issuer / id_token_ttl / client whitelist have moved into the DB (`ci_platform_connections` / `ci_app_settings` / `ci_oauth_clients`), the app no longer reads those env keys, so they are not listed below. Maintain them on the "System Configuration → Platform Management" page; when upgrading from an older version, re-enter the old env values there or import them once with `php cli/migrate-platform-connections.php` / `php cli/migrate-oidc.php`. `DATA_ENC_KEY` is a required key.

```ini
# ============ CI Systems ============
BUILD_MODE=jenkins,gitlab_ci,gitea_ci   # enabled CI sources, comma-separated (seed value on first boot)
CUSTOM_PUSH_LOG_ALLOWED_HOSTS=logs.example.com,ci.example.com   # required allowlist of hosts for the custom_push log proxy (comma-separated); unset = fail-closed, all log fetches rejected

# ============ Git Platforms ============
DEFAULT_GIT_PLATFORM=gitlab   # Fallback when a repository URL cannot be auto-detected

# ============ Admin Panel ============
ADMIN_USER=admin
ADMIN_PASSWORD=               # Created on first boot; DB takes precedence afterwards

# Note:
#   - For super_admin login, the system first validates against the admin_users DB record.
#   - The system falls back to app.env ADMIN_USER/ADMIN_PASSWORD only when the ci_admin_users table is empty (first deployment).
#   - This ADMIN_USER/ADMIN_PASSWORD pair is only used by the Devops-Glue API global admin fallback logic.
#   - To create a CD-specific account, create the account in the admin backend, assign Devops-Glue CD permissions, and then write it into the Devops-Glue CD's own app.env if that service supports it.
# PASSWORD_HASH_ALGO=bcrypt      # hash algorithm for NEW passwords: bcrypt (default) | argon2id
# ADMIN_LEGACY_TOKEN=false       # legacy base64 token for /docs access, off by default
# ADMIN_EMAIL=admin@example.com  # optional, seeded super-admin email; recommended when SSO is enabled

# ============ LDAP external identity source (optional) ============
# Requires the PHP ldap extension (php.ini: extension=ldap); local logins are unaffected when disabled.
# Login order: local admin_users → LDAP (must be pre-bound in ci_user_identities) → app.env fallback
LDAP_ENABLED=false
LDAP_HOST=ldap.example.com
LDAP_PORT=389
# Pick one transport: LDAP_USE_TLS = STARTTLS after connect (port 389); LDAP_USES_LDAPS = ldaps:// directly (usually 636)
LDAP_USE_TLS=false
LDAP_USES_LDAPS=false
LDAP_BASE_DN=ou=users,dc=example,dc=com
LDAP_BIND_DN=cn=admin,dc=example,dc=com
LDAP_BIND_PASSWORD=
LDAP_USER_FILTER=(uid=%s)      # %s is replaced with the login username
LDAP_ATTRS=uid,cn,mail,dn      # attributes read back after login (comma-separated); mail refreshes the stored email
LDAP_USER_DN_PATTERN=          # when non-empty, direct-bind mode is used, e.g. uid=%s,ou=users,dc=example,dc=com
LDAP_NETWORK_TIMEOUT=5
# LDAPS with a self-signed cert (pass-through vars read directly by the OpenLDAP client, not the app; for Docker set them in config/app.env):
LDAPTLS_CACERT=/path/to/ca.pem
LDAPTLS_REQCERT=never          # internal testing only, skip cert verification; forbidden in production

# ============ OIDC Provider (SSO issuer & signing) ============
# The issuer / id_token_ttl have moved into ci_app_settings and the client whitelist into ci_oauth_clients
# (maintained on the "System Configuration → Platform Management" page); the app no longer reads those env keys.
# OIDC_RSA_PRIVATE_KEY / OIDC_KEY_FILE stay in env / files and are not migrated.
# OIDC_RSA_PRIVATE_KEY=       # id_token signing key (RS256 PEM, \n-escaped); empty = auto-generated to OIDC_KEY_FILE
# OIDC_KEY_FILE=              # persistence path of the auto-generated key (absolute path required)

# ============ Devops-Glue CD pairing ============
# [CD-paired] = must match the Devops-Glue CD side character-for-character (see the "CD pairing keys" table at the end of this appendix)
# The single source of truth for the cd client (Secret / Redirect URI / owning system / enabled)
# is the DB: maintain it on the "OIDC / SSO Config" page, never keep it in a config file;
# CD_OIDC_SECRET / CD_OIDC_REDIRECT_URI are read by the CD container in a joint deployment
# and are also used as the seed source when bootstrapping a fresh database (empty ci_oauth_clients)
# — do not delete them in a joint deployment.
# Owning system: set the client's "Owning system" field to cd in the console (the DB wins);
# CD_OIDC_SYSTEM is no longer offered — CD never reads it, nor does Glue at runtime,
# and the seed defaults the cd client to cd anyway.
# CD_BASE_URL=https://cd.example.com   # read-only endpoint for CI to fetch CD deploy logs; empty = audit page degrades
# CD_API_TOKEN=               # [CD-paired] CD-side inbound static token (must match the CD side)

# ============ Sensitive-field encryption ============
DATA_ENC_KEY=                 # symmetric key encrypting ci_platform_connections (token/username/password) and ci_oauth_clients (secret)
                              # base64-encoded 32 bytes; generate: php -r "echo base64_encode(random_bytes(32));"
                              # missing = fail-closed error; leaked = all credentials decryptable; same value across replicas; loss = stored ciphertexts permanently unreadable

# ============ Database & Runtime Data ============
DB_DRIVER=mysql               # sqlite or mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=devops_glue
DB_USER=root
DB_PASS=your_password
DB_PATH=config/data/data.db   # SQLite only
DB_AUTO_MIGRATE=true          # Auto-create tables; false = run scripts in database/ manually (use php cli/migrate.php to create tables / add columns)

# LOG_PATH=/applogs/                   # app log directory (rotated daily by Logger)
# LOG_RETAIN_DAYS=30                   # app log retention days (0=keep forever)
# BACKUP_DIR=/data/backups             # backup output directory (bare-metal default: repo-root backups/)
# DB_BACKUP_ENABLED=0                  # Docker daily backup loop (CI/CD split files), 0=off
# DB_BACKUP_INTERVAL=86400             # backup loop interval in seconds
# GITLAB_ID_CACHE=                     # GitLab project-ID resolution cache path

# ============ Application ============
APP_ENV=production            # production / staging / development
APP_DEBUG=false               # debug mode: true shows detailed errors, false returns a generic 500
# API_ERROR_MESSAGE_COMPAT=false   # v2.11.8: API errors return i18n_key + params by default; enable only for older clients still expecting the plain-text message field
API_BASE_URL=http://127.0.0.1:8080   # external API base URL (Swagger UI / OpenAPI docs)
# CORS_ORIGIN=https://your-frontend.com   # CORS allowed origins (default * = all, comma-separated)
# SYSTEM_TYPE=ci              # instance type: ci (default) / cd / both, affects login permission checks
TRUSTED_PROXY_HOPS=0          # Number of reverse proxies in front (nginx etc.):
                              # 0 = direct (default, X-Forwarded-For ignored);
                              # 1 = one proxy (real IP taken from the rightmost XFF entry,
                              #     login-failure lockout is bucketed by that IP); increase for more layers
```

### CD pairing keys (CI↔CD)

Keys marked `[CD-paired]` are not one-sided Glue settings — they must match the Devops-Glue CD side character-for-character:

| Glue key | CD-side counterpart | Rule |
|---|---|---|
| cd client `secret` (on the OIDC / SSO Config page; the old env key `CD_OIDC_SECRET` is only for fresh-DB seeding) | CD backend `client_secret` | Any strong random string (Glue only compares byte-for-byte via `hash_equals`; no format requirement). Generate: `php -r "echo bin2hex(random_bytes(32));"`. Sync the same value to both sides via an ops channel; never commit it to git |
| cd client `redirect_uri` (on the OIDC / SSO Config page; the old env key `CD_OIDC_REDIRECT_URI` is only for fresh-DB seeding) | CD OIDC callback URL | scheme/host/port/path must match exactly; `client_id` is fixed as `cd` |
| `CD_API_TOKEN` | CD-side inbound static token | Bearer token CI sends when fetching CD deploy logs; identical on both sides (constant-time compare) |

Symptoms of a pairing mismatch: a cd-client `secret` mismatch → Glue answers `invalid_client` (401) when CD exchanges the token; a `redirect_uri` mismatch → rejected at the authorize step; either value empty → the `cd` client is dropped entirely (fail-closed) and CD cannot sign in via Glue.

> **Owning system `system` (a Glue-internal field; no CD-side counterpart, and it should not live in a config file)**: the cd client must declare `system=cd` — **maintain it on the "Owning system" field of the OIDC / SSO Config page (the DB wins)**. It decides which system's account permission is checked: when missing it falls back to `ci`, so CD accounts (`systems` containing `cd`) are rejected with `auth.no_ci_access`. The ~~`CD_OIDC_SYSTEM`~~ env key has exactly one role — a fresh-DB seeding input read only by the bootstrap seeder (it defaults the `cd` client to `cd`, so it never lands on `ci` by mistake); neither side reads it at runtime.

### Joint CI+CD deployment: shared vs. per-service variables

A joint deployment involves two services plus one shared MySQL:

- **CI** = this service (devops-glue, PHP): configured via `config/app.env` (under Docker some keys are injected/overridden by the repo-root `.env`)
- **CD** = the standalone Python service in the Devops_CD repo: when co-deployed it reads the **repo-root `.env`** via `env_file`; when deployed standalone it uses Devops_CD's own `.env`
- **Shared database**: inside the same `DB_NAME` database, CI writes the `ci_*` tables and CD writes the `cd_*` tables

> **Same database type is recommended, not required**: by default CI and CD connect to the **same** database (inside the same `DB_NAME`, CI writes `ci_*` and CD writes `cd_*`; the two table families never conflict), so both sides naturally use `DB_DRIVER=mysql`. This is not a hard constraint, though — the CI↔CD integration goes over HTTP APIs (RBAC, deploy logs, etc.) rather than direct reads of the other side's tables, so one side on mysql and the other on sqlite, or even fully separate databases, is supported in principle. The recommendation to use the same type (mysql for production, sqlite for lightweight setups) is only for operational and backup simplicity, not an integration requirement.

**① Shared keys (one value — a single entry in the root `.env` covers both services when co-deployed)**

| Key | Notes |
|---|---|
| `DB_HOST` / `DB_PORT` / `DB_NAME` / `DB_USER` / `DB_PASS` | Both services connect to the **same** shared database (`DB_HOST=mysql` when co-deployed; point both sides at the same MySQL when split) |
| Harbor connection | CI side lives in the DB ("Platform Connections" page); the CD side still reads env `HARBOR_BASE_URL` / `HARBOR_USER` / `HARBOR_PASSWORD`. Both must point to the same Harbor |
| `TZ` | Timezone |
| `DB_ROOT_PASS` | Used only by the MySQL container on **first-time volume initialization**; not an application credential (neither CI nor CD reads it at runtime) |

**② CI-only keys (CD never reads them)**

Everything else in Appendix A — CI systems (`BUILD_MODE`), Git platforms (`DEFAULT_GIT_PLATFORM`), admin panel, LDAP, the OIDC signing key (`OIDC_RSA_PRIVATE_KEY` / `OIDC_KEY_FILE`), `CD_BASE_URL` / `CD_API_TOKEN`, backup/log/cache, and the application keys (`APP_ENV` / `API_BASE_URL` / `CORS_ORIGIN` / `SYSTEM_TYPE` / `TRUSTED_PROXY_HOPS` etc.) — is read only by CI. Note that although `CD_BASE_URL` and `CD_API_TOKEN` start with "CD", they are configured on this service (the CI side).

**③ CD's own keys (CI never reads them; they live in CD's config)**

| Key | Notes |
|---|---|
| `SECRET_KEY` | CD's session-encryption key (`openssl rand -base64 32`; when co-deployed, compose refuses to start if it is empty) |
| `CI_API_URL` / `CI_API_TOKEN` | CD→CI calls: when co-deployed `CI_API_URL` is pinned to `http://devops-glue` by compose; `CI_API_TOKEN` is the plaintext token issued by this platform's "Integrated Services" page (see chapter 16) |
| CD's inbound static token | Same value as CI's `CD_API_TOKEN` (the Bearer CI sends when fetching CD deploy logs) |
| CD OIDC client's `client_secret` and callback URL | Same values as the cd client's `secret` / `redirect_uri` on CI's "OIDC / SSO Config" page (see the "CD pairing keys" table above) |

In one sentence: **shared keys are "configure once, effective for both sides"; pairing keys are "written on both sides, must be identical"** — paired keys are never read from each other; they are kept in sync via an ops channel.

**First deployment: the cd client is seeded automatically (since v2.11.2), or you can confirm it by hand**

Glue does not read `CD_OIDC_*` at runtime — the cd client only lives in the DB `ci_oauth_clients`. Since v2.11.2 a fresh database seeds it during bootstrap: when `ci_oauth_clients` is empty, the client rows are created from the root `.env` / `config/app.env` values `OIDC_ISSUER` / `CD_OIDC_SECRET` / `CD_OIDC_REDIRECT_URI` (optionally `CD_OIDC_SYSTEM`, defaulting to `cd`), and the log gets `Detected empty ci_oauth_clients (fresh database): auto-seeded OIDC configuration from env` — **no manual migration needed**, so CD no longer fails with "client_id or redirect_uri mismatch" right after deployment.

> **Configuring it in the console is still preferred** (the DB is the single source of truth): those env keys are only "fresh-DB seeding" input and play no part at runtime, so **do not keep them in a config file long term**; `CD_OIDC_SYSTEM` in particular need not be written at all (CD never reads it — change the owning system on the client's "Owning system" field instead). For the order and the cleanup checklist see User Manual section 10, "Migrating from env vars to the console (UI first)".

> Safety boundary of the auto-seeder: as soon as the table holds **any** row (added by hand in the admin panel), it stands down; hand-made configuration is never overwritten by env.

Alternatively add the `cd` client manually on the "System Configuration → Platform Management → OIDC / SSO Config" page (client_id=`cd`, secret, redirect_uri, owning system=`cd`, enabled). Afterwards maintain the callback/secret through that page (editing `.env` alone has no effect).

The three Docker deployment modes (single co-deployed compose / two composes on one host with the shared `devops-net` network / cross-host with port 3306 exposed) and the exact steps are covered in the FAQ entry "How do I deploy the CI and CD services together?".

### Bare-metal deployment: what to configure

On bare metal (nginx + php-fpm, no Docker) there is no root-`.env` injection — **all configuration goes into `config/app.env`** (start with `cp config/app.env.example config/app.env`). Minimal checklist:

1. **Database**: simplest is `DB_DRIVER=sqlite` (zero external dependencies); or `DB_DRIVER=mysql` + `DB_HOST=127.0.0.1` + an application account — import `database/mysql_init.sql` manually and grant privileges yourself (the Docker default account already has database-level ALL; bare-metal users must run `GRANT ALL PRIVILEGES ON devops_glue.* TO '<account>';`).
2. **At least one Git platform**: log in to the admin panel and fill in the URL + token of any platform on the "System Configuration → Platform Management → Platform Connections" page (stored in the `ci_platform_connections` DB table).
3. **Admin**: `ADMIN_USER` / `ADMIN_PASSWORD` (seeds the root admin on first boot only; the database takes precedence afterwards).
4. **When exposing SSO externally**: set the issuer explicitly on the "System Configuration → Platform Management → OIDC / SSO Config" page to the fully reachable external URL (mandatory behind a reverse proxy — runtime derivation ignores X-Forwarded-* and yields an internal address, surfacing as signature-verification failures).
5. **Sensitive-field encryption key**: `DATA_ENC_KEY` (base64-encoded 32 bytes; generate `php -r "echo base64_encode(random_bytes(32));"`). Missing = fail-closed error; must be backed up — loss makes stored tokens/secrets permanently unreadable.

Web tier: point nginx's `root` at the project's `public/` directory and rewrite to `index.php` via `try_files` — the repo's `config/docker/nginx.conf` is a ready-made template (replace the container path `/app` with your actual deployment path).

Scheduled jobs: in Docker they are driven by the worker container's supervisord sleep-loop; on bare metal use system cron to call the two CLIs (`cli/cleanup-pipeline-tags.php` hourly and `cli/backfill-pipeline-tags.php` every 30 minutes; the container keys `TAG_CLEANUP_INTERVAL` / `TAG_BACKFILL_INTERVAL` are replaced by the cron schedule on bare metal). The cron examples and caveats (run as the same user as php-fpm, log directory must be writable, the two admin-panel switches must be enabled first or the CLIs skip, and the CLIs carry a `ci_cache` distributed lock) are in the Architecture guide's "Bare-metal deployment" section.

Additional notes:

- Logs need no logrotate: Logger rotates and prunes by `LOG_RETAIN_DAYS` (default 30 days) itself.
- Backups: with `BACKUP_DIR` unset, output goes to the repo-root `backups/`; `DB_BACKUP_ENABLED` / `DB_BACKUP_INTERVAL` exist only for the Docker container backup loop and have no effect on bare metal.
- For joint deployments, see the previous section for shared vs. per-service keys; a standalone bare-metal CD deployment works the same way — each side reads only its own config file.

---

## Appendix B: CORS Configuration

Only the allowed origins are configurable: edit `config/settings.php`, or simply set the `CORS_ORIGIN` environment variable (comma-separated for several origins, `*` = all).

```php
'cors' => [
    'allowed_origins' => ['https://your-frontend.com'],   // allowed domains
]
```

Allowed methods and headers use the middleware defaults (GET / POST / PUT / DELETE / PATCH / OPTIONS; `Content-Type` / `Authorization` / `X-Requested-With` / `Accept`). To change them, add `allowed_methods` / `allowed_headers` to the `cors` block yourself (the middleware reads them).

---

## Appendix C: Multi-Environment Deployment

The system supports environment separation via `APP_ENV` (production / staging / development):

- `app.env`: Base config (contains real passwords, gitignored)
- `app.env.staging`: Staging overrides (e.g. `APP_DEBUG=true`)
- `app.env.local`: Local overrides (gitignored, personal tweaks)

Loading priority: `app.env.local` > real environment variables (Docker `env_file` / shell export / `SetEnv` / panel env vars) > `app.env.{APP_ENV}` > `app.env`; when `app.env.local` exists the keys it defines are final. The loading logic lives in `src/Support/EnvFileLoader.php`.

Default `APP_ENV=production` does not require additional files. See `docs/Technical-Guide.md` (English) or `docs/技术文档.md` (Chinese) for details.

---

## Appendix D: Custom Git Platform Integration

You can integrate any Git platform without modifying core source code.

### 1. Write a Provider class

Create an adapter in `src/Service/Git/` implementing `GitProviderInterface`:

```php
namespace App\Service\Git;

class BitbucketService implements GitProviderInterface
{
    public function getName(): string { return 'bitbucket'; }
    public function matchUrl(string $url): bool { return str_contains($url, 'bitbucket'); }
    public function getApiVersion(): string { return 'v2'; }
    public function getBranches(string $repository): array { /* fetch branches with pagination */ }
    public function getTags(string $repository): array { /* fetch tags with pagination */ }
    public function setCommitStatus(string $repository, string $sha, string $state, string $context, string $description, string $targetUrl = ''): array { /* write back commit status */ }
}
```

> `GitProviderInterface` has 6 methods, all required: `getBranches`, `getTags`, `setCommitStatus`, `getName`, `matchUrl`, `getApiVersion`.

### 2. Register in `config/settings.php`

```php
'git' => [
    'custom_providers' => [
        [
            'class'  => 'App\\Service\\Git\\BitbucketService',
            'config' => [
                'name'         => 'bitbucket',
                'base_url'     => 'https://api.bitbucket.org/2.0',
                'token'        => env('BITBUCKET_TOKEN', ''),
                'api_version'  => 'v2',
                'matcher'      => function (string $url): bool {
                    return str_contains($url, 'bitbucket');
                },
            ],
        ],
    ],
],
```

### 3. Auto-discovery

No further source changes needed. The system automatically discovers and registers custom providers on startup.

> **Note:** A custom platform is not part of the fixed platform list on the Platform Connections page, so it has no independent `app.env` variable (e.g. `BITBUCKET_TOKEN`) and no DB row. Supply its URL / token from the adapter (extend `git.custom_providers` in `config/settings.php`, or extend `AppConfig` yourself).

### 4. Adding Built-in Platforms

To add a built-in platform (GitLab/Gitee/GitHub/Gitea style), modify:

- `src/Service/Git/XxxService.php` (adapter)
- `config/container.php` (ProviderRegistry registration)
- `config/AppConfig.php` (`getXxxConfig` + `getDefaultApiVersion` + `getGitPlatformsConfig`)
- `config/settings.php` (config sections)
- `config/app.env.example` (environment variable declarations)

---

## Appendix E: Single Sign-On (OAuth2 / OIDC)

Glue ships a built-in OAuth2 / OIDC Provider, letting Jenkins / Harbor / GitLab (OIDC) sign in with a Glue account.

See [Single-Sign-On.md](Single-Sign-On.md) for setup steps, per-system integration config, and role mapping.
