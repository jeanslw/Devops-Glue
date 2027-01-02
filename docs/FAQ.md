# Devops-Glue API FAQ

> *Version:v2.11.8 Last updated: 2026-12-04*

## Table of Contents

- [Getting Started](#getting-started)
- [Configuration & Startup](#configuration--startup)
- [Build & CI](#build--ci)
- [Mapping Management](#mapping-management)
- [Authentication & Permissions](#authentication--permissions)
- [Harbor & Security Scanning](#harbor--security-scanning)
- [Database & Performance](#database--performance)
- [Git Platform Integration](#git-platform-integration)
- [Internationalization (i18n)](#internationalization-i18n)

---

## Getting Started

### Q: What are the runtime requirements?

- **PHP 8.1+** with extensions: `pdo_sqlite` or `pdo_mysql`, `curl`, `json`
- Database: SQLite (out of the box) or MySQL 8.0+ / MariaDB 10.4+
- With Docker, no manual dependency installation is needed

### Q: How do I get started quickly?

```bash
cp config/app.env.example config/app.env
# Edit app.env — at minimum the DB connection and the seed admin credentials.
# Git / Harbor / Jenkins connections live in the DB: configure them on the
# admin "System Configuration → Platform Management → Platform Connections" page after first login.
composer install --no-dev
php -S 0.0.0.0:8080 -t public/
```

Open `http://localhost:8080` in your browser. Default credentials come from `ADMIN_USER` / `ADMIN_PASSWORD` in `app.env`.

### Q: How to deploy with Docker or Podman?

`docker-compose.yml` (repo root) provides a full deployment setup with MySQL included.

```bash
docker compose up -d --build
```

Podman uses the same compose file and supports rootless deployment:

```bash
podman compose up -d --build
```

The minimum Podman baseline is **Podman 4.7.0+** with **Docker Compose v2.2.0+** as the external provider; verify with `podman --version` and `podman compose version`. Stable `podman-compose` v1.6.0 is not supported for this Compose file because it does not reliably enforce `env-check` success through `service_completed_successfully`; the corrected exit-code handling is currently only on its development branch.

On WSL, point `PODMAN_COMPOSE_PROVIDER` to the Linux-installed Docker Compose binary, not a Windows provider that generates `D:\...` paths. Rootless deployment requires container DNS (netavark/aardvark-dns) and subuid/subgid configuration. On WSL/DrvFS, chmod and chown may not persist; verify mapped ownership and permissions on the target Linux host.

### Q: How to deploy CI + CD services together?

There are three deployment modes for the CI (devops-glue) and CD (devops-cd) services:

**1. Same host — single `docker-compose.yml` (recommended)**

`docker-compose.yml` already contains a commented `devops-cd` block. Uncomment it:

```bash
# Edit docker-compose.yml, uncomment the devops-cd section (# devops-cd: → devops-cd:)
docker compose up -d
```

This launches CI, CD, and MySQL in one go. Both services connect to `devops-mysql` via container DNS. The CD service's `app.env` should set `DB_HOST=devops-mysql`.

**2. Same host — separate compose files**

Deploy CI and CD independently. They share MySQL, so you must create a shared network first:

```bash
# In the CI project
docker network create devops-net
# or
podman network create devops-net
docker compose up -d
# or
podman compose up -d

# In the CD project
# Ensure the CD's compose file uses the same network:
#   networks:
#     default:
#       name: devops-net
#       external: true
docker compose up -d
# or
podman compose up -d
```

The CD service's `app.env` should set `DB_HOST=devops-mysql` (container DNS resolves across the shared network).

**3. Separate hosts**

When CI and CD run on different machines, MySQL must be accessible from outside Docker:

- CI host: in `docker-compose.yml`, expose MySQL port:
  ```yaml
  mysql:
    ports:
      - "3306:3306"
  ```
- CD host: in its `app.env`, point to the CI host:
  ```env
  DB_HOST=<CI_HOST_IP>
  DB_PORT=3306
  DB_NAME=devops_glue
  DB_USER=root
  DB_PASS=<CI_MYSQL_ROOT_PASSWORD>
  ```
- Firewall: allow CD host access to CI host's port 3306

### Q: Why is the homepage empty?

You need to configure mapping relationships in the admin panel (`/admin`). After first deployment, visit `/admin`, log in, and click "Auto Discover" or manually add mappings.

---

## Configuration & Startup

### Q: What does "three-layer app.env loading" mean?

File loading order (later overrides earlier):
1. `config/app.env` — Base config (gitignored, contains real passwords)
2. `config/app.env.{APP_ENV}` — Environment override (e.g., `app.env.production` / `app.env.staging`)
3. `config/app.env.local` — Local override (gitignored, personal tweaks)

Effective priority: `app.env.local` > real environment variables (Docker `env_file` / shell export / `SetEnv` / panel env vars) > `app.env.{APP_ENV}` > `app.env`.

- When `app.env.local` exists, the keys it defines are final (they even beat real environment variables);
- `APP_ENV=production` only loads `app.env`; `app.env.production` is not needed;
- The override logic lives in `src/Support/EnvFileLoader.php` (shared by Bootstrap and the bin/cli scripts), so loading behaviour only has to change in one place.

### Q: Why don't app.env changes take effect?

- The same key is shadowed by a higher-priority source: `config/app.env.local`, `config/app.env.{APP_ENV}` and real environment variables (Docker `env_file`, Apache `SetEnv`, panel env vars) all outrank `app.env`
- The reverse trap (before 2.8.6): a key written in `app.env.local` but already defined in `app.env` did **not** take effect — the override layers wrongly used `Dotenv::createUnsafeImmutable()`, and phpdotenv's Immutable means "do not write if the variable already exists". Fixed by switching to `createUnsafeMutable()`
- Some config (e.g., `build_mode`, mapping data) is persisted to the database on first boot, and the DB takes precedence thereafter
- Runtime configuration can be modified in the admin panel instead of editing `app.env`
- If you must reload from `app.env`, delete the corresponding row in `ci_app_settings` and restart
- **Since v2.10.0**, the Git / Harbor / Jenkins connections and OIDC/SSO config are moved into the DB (`ci_platform_connections` / `ci_oauth_clients` / `ci_app_settings`): the application **no longer reads** the `*_BASE_URL` / `*_TOKEN` / `HARBOR_*` / `JENKINS_*` / `*_OIDC_*` connection env keys, so changing them naturally does nothing. To change a connection, go to the admin "System Configuration → Platform Management → Platform Connections" / "OIDC / SSO Config" page, or run `cli/migrate-*` to migrate old values (see "Configuration migration" below).

### Q: Docker deployment: why don't changes to HARBOR_* in `config/app.env` take effect?

> **Since v2.10.0**: the Harbor connection (~~`HARBOR_BASE_URL`~~ / ~~`HARBOR_USER`~~ / ~~`HARBOR_PASSWORD`~~) has moved into the DB (`ci_platform_connections`) and the app no longer reads env, so the "root `.env` override" described here no longer applies to the Harbor connection keys — edit Harbor on the "System Configuration → Platform Management → Platform Connections" page. The explanation below only applies to keys still read from env (`DB_*`, `SECRET_KEY`, `CI_API_TOKEN`, `DATA_ENC_KEY`, etc.).

Root `.env` is the Docker Compose shared variable file; `env_file` injects it into the container as **real environment variables**, and the app gives OS env vars priority (layer 1 of `src/Support/EnvFileLoader.php` uses `Dotenv::createImmutable`), which **overrides same-name keys in `config/app.env`**. Therefore:

- Under Docker, the keys still read from env (`SECRET_KEY` / `CI_API_TOKEN` / `DB_*`, etc.) always follow the **root `.env`**; same-name entries in `config/app.env` are silently overridden;
- Exception: if `config/app.env.local` exists inside the project, the keys it defines win over everything — **including the real environment variables injected by `env_file`** (that file is gitignored and normally absent from the image);
- Placeholder values left unchanged in root `.env` (e.g. `CD_BASE_URL=http://YOUR_CD_URL`) take effect too — if CD calls hit `YOUR_CD_URL`, check whether root `app.env` was updated;
- Bare-metal deployments have no `env_file` injection, so editing `config/app.env` is enough.

### Q: After upgrading to v2.10.0, the Git / Harbor / Jenkins / OIDC config moved from env to DB — how do I migrate?

Since v2.10.0 the **DB is the single source of truth** for these connection settings; the app no longer reads env:

- Git / Harbor / Jenkins (six platforms) → `ci_platform_connections` (admin "System Configuration → Platform Management → Platform Connections" page)
- OIDC client whitelist → `ci_oauth_clients`; issuer / id_token_ttl → `ci_app_settings` (admin "OIDC / SSO Config" page)

After upgrading to v2.10.0, run each offline migration script once to move the old env values into the DB:

```bash
php cli/migrate-platform-connections.php   # env → ci_platform_connections
php cli/migrate-oidc.php                   # env → ci_app_settings + ci_oauth_clients
```

Both scripts are **idempotent and non-destructive**: existing DB values / rows are not overwritten, only "env has a value, DB has none" items are filled in; at the end they also encrypt any remaining plaintext sensitive columns. Exit code 0 = done (including "nothing to migrate"), 1 = fatal (DB unreachable, table missing, missing `DATA_ENC_KEY`, etc.). Once the values are visible in the admin panel, you may delete these connection keys from `config/app.env` (the app will never read them again) — with **two exceptions**: `CD_OIDC_SECRET` / `CD_OIDC_REDIRECT_URI` must **stay** because the CD container reads them in a joint deployment, while `CD_OIDC_SYSTEM` is optional for fresh-DB seeding only and read by neither CD nor Glue at runtime — delete it after migration (set ownership in the console). For the full order and cleanup checklist see User Manual section 10, "Migrating from env vars to the console".

> Note: the signing private key `OIDC_RSA_PRIVATE_KEY` / `OIDC_KEY_FILE` is **not** migrated — it is always env / file; multi-replica deployments must still inject the same private key.

### Q: Every request logs "deprecated connection / OIDC env keys detected" — how do I stop the flood?

This is not a failure: it is the bootstrap self-check telling you that old keys are still present — but **older builds repeated it per request**. The check runs inside `Database::bootstrap()`, and every php-fpm request is its own life cycle, so an in-process guard cannot stop it: the container log fills up with the same line (very visible under WSL / Docker) and real problems get buried.

**Since v2.11.2 the warning is deduplicated by a "state fingerprint"**: the fingerprint ("which keys are left" + the current `APP_VERSION`) is stored in `ci_app_settings.boot_warn_deprecated_env_keys`, so:

- fingerprint unchanged → **no repeat** across requests, restarts or replicas (upgrading to that build makes the flood stop);
- fingerprint changed (keys added/removed, version upgraded) → it warns once more, which is the real "something changed" signal;
- want it to remind you again on purpose? Delete that `boot_warn_*` row and restart (useful for review).

The same dedupe covers the other per-request bootstrap notices: a non-PEM private key, an unreadable key file, schema probe-list drift, and the "seeded admin password not changed yet" reminder (the last one disappears by itself once the password is changed).

**Then act on the keys** (order: User Manual section 10): migrate, confirm the values in the console, and only then remove them from config files. Note the `CD_OIDC_SECRET` / `CD_OIDC_REDIRECT_URI` named in the warning: in a joint deployment the **CD container still reads them** (CD has no other source), so do not delete them from the shared `.env` even when Glue's DB already holds the same value.

### Q: This is a brand-new deployment with a brand-new database — do I still have to run a migration by hand?

**No.** Since v2.11.2 the app seeds it during bootstrap: when `ci_oauth_clients` is still an **empty table** (= never configured), `Database::bootstrap()` writes the issuer and the client rows from whatever env already holds (`OIDC_ISSUER` / `OIDC_ID_TOKEN_TTL` / `CD_OIDC_SECRET` / `CD_OIDC_REDIRECT_URI`, plus `JENKINS_OIDC_*`), and logs `Detected empty ci_oauth_clients (fresh database): auto-seeded OIDC configuration from env`.

So a joint deployment (CD signing in through Glue) no longer runs into the old "env is perfectly filled in, yet nothing can sign in after deployment (`/oauth/authorize` returns 400)".

Safety boundary (it only fixes the "never configured" case):

- **any** existing row in the table (added by hand in the admin panel, or written by the migration script) → the seeder stays out; hand-made configuration is never overwritten by env;
- only non-empty env items are written; a failed seeding is logged and does not block startup (a failed bootstrap would not even serve the login page);
- the signing key `OIDC_RSA_PRIVATE_KEY` / `OIDC_KEY_FILE` stays in env / file and is never seeded.

Running `cli/migrate-oidc.php` once is still recommended when upgrading from an older release, or when you want the item-by-item "written / skipped" detail (it is idempotent: existing DB values and rows are skipped):

```bash
docker compose exec web php cli/migrate-oidc.php

# Or do it entirely by hand on "System Configuration → Platform Management → OIDC / SSO Config"
```

> `CD_OIDC_SYSTEM` sets the `system` (owning system) column of the seeded row and is **optional**: both the auto-seeder and the migration script default the `cd` client to `cd` (the raw default is `ci`, which makes CD-only accounts fail with `auth.no_ci_access`). It is **not a CD-side setting** — CD never reads it; it is a **Glue DB item**, so maintain it on the client's "Owning system" field in the console (env is only seeding / migration input and the key is no longer offered in config files). See "Login works without `CD_OIDC_SYSTEM=cd` — why?" below and User Manual section 10.

### Q: After clicking "Sign in with Glue" in CD, it says "unified login service temporarily unavailable" and DevTools shows `GET /api/me` 401?

This combination means the **authorize step already succeeded** (CD got an authorization code) and the failure is in CD's callback that exchanges the code for a token:

- CD's backend log shows: `OIDC 登录 校验失败：token 端点返回 HTTP 500`
- Glue's php-fpm access log shows `POST /index.php 500` with the Basic-auth user `cd` (i.e. `POST /oauth/token`)
- Because the callback failed, CD never establishes a session, so the frontend's `/api/me` is 401 afterwards

**The most common cause: `OIDC_RSA_PRIVATE_KEY` was set to something that is not a PEM key** (e.g. a `deprecated_env_keys_xxx` placeholder). Both id_token signing and JWKS publishing parse that key, and a parse failure is a 500.

Three checks (all three should be clean):

```bash
# (1) JWKS must be 200 and return {"keys":[...]}
curl -s -o /dev/null -w '%{http_code}\n' http://<glue-host>/.well-known/jwks.json
# (2) the CD login URL must be 302 (not 400)
curl -s -o /dev/null -w '%{http_code}\n' 'http://<glue-host>/oauth/authorize?response_type=code&client_id=cd&redirect_uri=<CD callback>&scope=openid+profile+email+groups&state=x'
# (3) the container log should contain no "OIDC: 私钥解析失败"
docker compose logs web | grep -i 'OIDC'
```

Fix: **leave `OIDC_RSA_PRIVATE_KEY` empty** in `config/app.env` (it is auto-generated and persisted to `OIDC_KEY_FILE` — the easiest option), or supply a valid RS256 PEM (multi-line PEM escaped as `\n`):

```ini
OIDC_RSA_PRIVATE_KEY=
```

Then recreate the containers: `docker compose up -d --force-recreate web worker`.

> The compose pre-flight check covers this: when `OIDC_RSA_PRIVATE_KEY` is non-empty and does not start with `-----BEGIN`, `docker compose up` aborts with a clear message instead of starting a broken instance.

> Every trap on this path now reports in place and leaves a log line — no more guessing:
> - **a 500 always leaves a log**: the error handler records uncaught exceptions as `ERROR` with class / file:line / method / path / stack trace, so `docker compose logs web | grep -i 'OIDC\|error'` or a search for `/oauth/token` in the application log finds it;
> - **the signing key set to a non-PEM placeholder**: it throws `OIDC: OIDC_RSA_PRIVATE_KEY …` before signing, and the startup self-check warns about it earlier still;
> - **an unreadable key file** (typically `root:root 0600`): no longer silently swapped for an in-memory key (which flaps `kid` and makes verification fail at random) — it throws `OIDC: 私钥文件不可读：/data/cache/oidc_rsa.pem`;
> - **an unwritable key file**: it also fails loudly and points at `chown www-data:www-data <dir>`;
> - **CD's login page separates upstream failures**: a Glue 5xx now reports "the unified login service returned a server error … check the Glue container log" instead of reusing the generic "cannot reach Devops-Glue" line.

**Two easy traps (Docker Desktop / WSL2)**:

1. `config/app.env` is a **single-file bind mount** — **do not** edit it with `sed -i` or by "saving" from an editor: that swaps the inode, breaks the mount, and the container fails to start (`no such file or directory`). Write in place instead (e.g. `sed 's#old#new#' f > /tmp/x && cat /tmp/x > f`), or re-bind with `docker compose up -d --force-recreate web worker` after editing.
2. The file behind `OIDC_KEY_FILE` must be **readable** by the php-fpm user (`www-data`). If it was ever generated as root (e.g. by hand-running a CLI via `docker exec`), it becomes `root:root 0600`, `www-data` cannot read it, the key is regenerated in memory on every request, `kid` changes each time (JWKS flapping), and CD's signature verification fails every time. Fix it with:
   `docker exec <web-container> chown www-data:www-data /data/cache/oidc_rsa.pem`
   When php-fpm generates it normally, it is already owned by `www-data` — no action needed.

### Q: Why doesn't `restart` pick up my changes to the root `.env`?

The root `.env` (`DB_*` / `CD_OIDC_SECRET` / `CD_OIDC_REDIRECT_URI` / `CI_API_TOKEN` / `SECRET_KEY`, etc.) is injected into the container as **real environment variables** by Compose's `env_file` **at container-create time**. `docker compose restart` only stops and starts the same container — the env vars were baked in at creation and are **not re-read from `.env`** — so after editing and restarting, the app still sees the old values (classic symptom: you set `CI_API_TOKEN`, restart CD, and it still complains about a bad token — you must `down` then `up` for it to take effect).

The correct approach: after editing the root `.env`, run `docker compose up -d` (or a full-stack `docker compose down && docker compose up -d`) to **recreate the containers**; Compose compares the `env_file` content hash and automatically recreates the changed containers (data volumes are preserved by default). Add `--force-recreate` to force a full rebuild.

In a joint deployment that includes CD, **do not recreate only web/worker**: `CD_OIDC_SECRET` / `CD_OIDC_REDIRECT_URI` / `CI_API_TOKEN` are all read by the CD container via `env_file`, so omitting CD leaves it in the same "set the token, still need down-then-up" trap. Recreate scope by deployment shape:
- CD and CI share one Compose file (uncomment `devops-cd`): `docker compose up -d --force-recreate web worker devops-cd`;
- CD is a separate Compose file: go to the CD directory and run `docker compose up -d` there.

> Contrast: `config/app.env` is a bind-mount file that Glue reads live through `EnvFileLoader` at startup, so editing it and running `restart web` is enough (but do **not** edit it with `sed -i` — that swaps the inode and breaks the mount, see the next entry).

### Q: Login works without `CD_OIDC_SYSTEM=cd` — why?

Because it is **not a CD-side setting at all**, and the problem it addresses already has fallbacks:

- **CD never reads it**: CD only requires `OIDC_ISSUER` / `CD_OIDC_SECRET` / `CD_OIDC_REDIRECT_URI` (its `oidc_client_id` is hard-wired to `cd` in `backend/config.py`, and the compose pre-flight checks only those three). Writing `CD_OIDC_SYSTEM=cd` into CD's `.env` does nothing.
- **Glue reads it only during "env → DB" seeding**: it sets the **`system` (owning system)** column of the `cd` row in `ci_oauth_clients`. At runtime Glue does not read it either.
- **Login works without it** for two reasons:
  1. since **v2.11.2** both the auto-seeder and `cli/migrate-oidc.php` **default the `cd` client's owning system to `cd`** (the older migration script stored an empty value as `ci` — that is when you had to set it explicitly);
  2. even if the row ended up as `ci`, **any account whose `systems` contains `ci` passes** — Glue's seeded admin is `ci,cd`, which is why signing in as admin always works.
- **The only case that bites**: a **CD-only account** (User Management → "Access Systems = CD Only") signing into a `cd` client whose **owning system is `ci`** → Glue's login page returns 401 `auth.no_ci_access`. Fix: set that row's "Owning system" to `cd` and save — **no env change, no restart**.

Conclusion: a new deployment can leave `CD_OIDC_SYSTEM` unset; it only matters when seeding from env and wanting the ownership stated explicitly. Full walk-through: User Manual section 9.

### Q: Brand-new database + brand-new CD — which items do I configure in the Glue console to reach a working login?

CD login has to pass **four gates**; the missing one determines which side reports the error (always check which side first, then use the table):

| Gate | Where in the Glue console | What you see when it is missing |
|---|---|---|
| ① The `cd` client row (secret / redirect_uri / enabled) | System Configuration → Platform Management → **OIDC / SSO Config** | Glue's authorize page: **400 "invalid OAuth request"** |
| ② The Issuer (Glue's public URL) | Same page (Issuer field) | CD reports 502 / discovery's `issuer` does not match (looks like "the key is wrong") |
| ③ The account's "Access Systems" includes CD, and its role exists | **User Management** | Glue's login page: 401 `auth.no_ci_access`; CD bounces to `/login?error=errors.no_cd_access` or `errors.identity_unavailable` |
| ④ The integrated service is enabled + `CI_API_TOKEN` | **API Management → 🔌 Integrated Services** (+ CD's `.env`) | CD bounces to `/login?error=errors.cd_not_enabled` / `errors.cd_not_deployed` |

Shortest path (details and per-step verification commands: User Manual section 9):

1. On "OIDC / SSO Config" set **Issuer = Glue's public URL**; add a `cd` client whose **Redirect URI / Secret match CD's `CD_OIDC_*` character for character**, set **Owning system = `cd`**, tick **Enabled** and save.
2. In "User Management" make sure the account's **"Access Systems" includes CD** ("CD Only" or "CD + CI"), and that its **role exists** (the seeded `ci,cd` admin is the easiest).
3. On the "API Management" page, tick "Enable" on the **🔌 Integrated Services** card → **copy the plaintext token, which is shown once** → paste it into CD's `CI_API_TOKEN` (ticking it is also what creates CD's tables).
4. In CD's `.env` mirror `OIDC_ISSUER` / `CD_OIDC_SECRET` / `CD_OIDC_REDIRECT_URI` from step 1, plus `CI_API_URL` / `CI_API_TOKEN` / `CD_API_TOKEN` / `SECRET_KEY` / `DB_*`.
5. Click "Sign in with Glue": it should land on Glue and render the **login form** (not a 400), then 302 back to CD's home page.

Three self-check commands:

```bash
# (1) issuer / jwks_uri must both be external addresses
curl -s https://glue.example.com/.well-known/openid-configuration | jq .issuer,.jwks_uri
# (2) the cd client is registered: this must render the login form, not a 400
curl -s -o /dev/null -w '%{http_code}\n' "https://glue.example.com/oauth/authorize?response_type=code&client_id=cd&redirect_uri=<CD callback>&scope=openid+profile+email+groups&state=x"
# (3) the integrated service is authorized (using the cd-service plaintext)
curl -s -H "Authorization: Bearer dg_xxx" http://glue.example.com/api/integration/services/cd | jq .enabled
```

### Q: Signing into CD with a Glue account is refused: `auth.no_ci_access` vs `errors.no_cd_access` vs `errors.identity_unavailable`?

The three keys come from **different sides** and mean different things — do not conflate them:

| What you see | Shown on | Meaning | Fix |
|---|---|---|---|
| 401 `auth.no_ci_access` | **Glue's login page** (CD has not been reached yet) | The client's declared owning system does not match the account's `systems`: the account lacks `cd`, or the `cd` client's owning system was stored as `ci` | In "User Management" add CD to the account's "Access Systems"; or set the `cd` client's "Owning system" to `cd` (see the `CD_OIDC_SYSTEM` question) |
| `/login?error=errors.no_cd_access` | **CD's login page** | CD's own re-validation (`_has_system(systems, 'cd')`) refuses it: the account's `systems` in Glue does not contain `cd` | Same fix; after the change it takes effect **within one re-validation window (60s by default)** — otherwise sign in again |
| `/login?error=errors.identity_unavailable` | **CD's login page** | The account was deleted in Glue, or **the role is dangling** (role deleted/renamed → `GET /api/rbac/roles/{role}/permissions` returns 404) — CD is **fail-closed** here and never downgrades to "zero permissions" | Point the user at a role that **exists**; once the role row is back it recovers within one window |

Two notes:

- Glue's `systems` is the **"Access Systems"** field ("CI Only" / "CD Only" / "CD + CI"); to sign into CD it must be one of the two **containing `cd`**;
- If the page instead reports a "server error", it is an upstream failure rather than an authorization problem — see the next question and the "unified login service temporarily unavailable" one.

### Q: CD reports "CD not enabled / not deployed" (`errors.cd_not_enabled` / `errors.cd_not_deployed`)?

These are CD's **deployment gates**: before letting a login through, CD asks Glue whether the service is authorized and whether CD's tables exist.

- `errors.cd_not_enabled`: **the integrated service is not enabled in Glue** (= Devops-CD has not been authorized to co-exist with this platform). Fix: Glue console → "**API Management**" → the **🔌 Integrated Services** card at the top → tick "Enable" on `CD 部署服务` → confirm. The same transaction issues the service token (**plaintext shown once** — paste it into CD's `CI_API_TOKEN`).
- `errors.cd_not_deployed`: **enabled, but CD's business tables are not fully created** (the message lists the missing tables). Normally ticking "Enable" creates them using the current migration mode; if a table is still missing, create it as prompted or tick "Enable" once more.
- Immediately 401 / "service unavailable" **after** a successful login: usually a wrong or revoked `CI_API_TOKEN` (CD re-validates identities via Glue's `/api/rbac/*`). Re-fetch it from the Integrated Services card — unticking the box only **freezes** it (credential kept, re-ticking restores the **same** token and CD needs no changes); ⛔ revoking it in the token list and then ticking "Enable" **reissues a new credential** (update CD afterwards).
- These actions are visible to `super_admin` only.

### Q: Error: "DB_DRIVER must be sqlite or mysql"?

`DB_DRIVER` in `app.env` is missing or misspelled. Make sure the value is exactly `sqlite` or `mysql`.

### Q: SQLite error: "unable to open database"?

The directory that holds the database file is not writable by the runtime user. The path depends on how you deploy:

- **Bare metal**: default is `config/data/data.db` (when `DB_PATH` is unset). Make `config/data/` writable by the PHP user: `chmod 755 config/data/` (do not use 777).
- **Docker**: the image sets `DB_PATH=/data/db/data.db`, and compose bind-mounts `./data/db:/data/db`. The entrypoint chowns that directory to `www-data`; you usually do not need a manual chmod. If it still fails: ensure `./data/db` exists on the host and `/data/db` inside the container is owned by `www-data`.

If an old container stored the DB in the writable layer and you are adding the `./data/db` mount now, the empty host directory hides the old file. Copy it out first: `docker cp <old-container>:/data/db/data.db ./data/db/data.db`, then recreate.

### Q: How to switch from SQLite to MySQL?

1. Update `app.env` with `DB_DRIVER=mysql` and MySQL connection details
2. If you have existing SQLite data, manual migration is needed (no automatic migration between drivers)
3. Tables are auto-created in MySQL on first boot (`DB_AUTO_MIGRATE=true`)

---

## Build & CI

### Q: Which CI systems are supported?

Devops-Glue integrates via two complementary CI modes, so **theoretically all CI systems are supported**:

- **Pull-based CI (built-in)**: controlled by the enabled CI source set, with built-in support for **Jenkins**, **GitLab CI**, **Gitea Actions**, and **GitHub Actions**:
  - `jenkins` — Jenkins
  - `gitlab_ci` — GitLab CI
  - `gitea_ci` — Gitea Actions
  - `github_actions` — GitHub Actions
  - (multi-select, stored as a comma-separated set)
- **Push-based CI (Custom_Push)**: controlled by the independent `custom_push_enabled` switch. Users report build results by calling `/api/build/{path}/report` from their own CI scripts, so **any CI tool** (GitHub Actions, Drone, Gitee Go, Travis CI, CircleCI, self-hosted scripts, etc.) can be integrated.

### Q: build_mode switch doesn't take effect?

Check if the `build_provider` field of each mapping item matches the actual build system. The `build_provider` field in the mapping table determines which CI system handles that project.

### Q: Error: "Build system 'xxx' not configured"?

The selected `build_mode` enables a system whose platform connection is not configured yet (maintained on the admin "System Configuration → Platform Management → Platform Connections" page, stored in the `ci_platform_connections` DB table):
- `jenkins` → requires the Jenkins URL
- `gitlab_ci` → requires the GitLab URL + token
- `gitea_ci` → requires the Gitea URL + token

### Q: Build trigger timeout (504)?

Triggering a build is a synchronous HTTP request, and the per-CI timeouts are fixed in code: Jenkins **30 s** (`JenkinsService`), GitLab CI / GitHub Actions / Gitea Actions **15 s**, Harbor **10 s**. Exceeding it returns 504 and **no environment variable affects it**. A 504 usually means Jenkins itself is slow, or nginx / PHP-FPM timed out first — check Jenkins latency or raise the gateway timeout.

### Q: Pipeline list is empty?

- Jenkins: verify the Job exists and has run at least once
- GitLab CI: verify the project path and permissions are correct
- Confirm the `job_name` or `current_path` in the mapping table matches reality

### Q: How does concurrent Jenkins + GitLab CI support work?

The system abstracts both through the `BuildProvider` interface. Each record in `ci_job_git_map` specifies its `build_provider`, and API calls are automatically routed to the corresponding build engine.

### Q: How to configure a Jenkins job to work with parameterized Git branches?

Devops-Glue passes branch info to Jenkins via build parameters. Your Jenkins job must be set up to accept them:

1. **Install Git Parameter plugin** in Jenkins (if not already installed)
2. In the job configuration, add a **Git Parameter** build parameter:
   - Name: e.g., `branch` or `git_branch`
   - Parameter Type: `Branch`
   - Default Value: `main`
3. Under **Source Code Management → Git → Branches to build**, set:
   - Branch Specifier: `${branch}` (your parameter name)
4. In the Git Parameter **Advanced** settings:
   - Branch Filter: `origin/(.*)`

This tells Jenkins to accept any branch passed via the build parameter, rather than building a fixed branch. When devops-glue triggers a build, it passes the selected branch as the parameter value.

### Q: Trigger build fails with "branch not found"?

- Ensure the Git Parameter plugin is installed and configured in the Jenkins job
- Verify the parameter name in the Jenkins job matches what devops-glue passes
- Check that the Branch Filter regex is correct: `origin/(.*)` matches all remote branches

### Q: What is Custom_Push mode?

Custom_Push is a push-based CI mode where users push build status, log URL, and image tags to Devops-Glue via their own CI scripts. Devops-Glue only stores metadata and log URL pointers, does not participate in builds or store log content. Enabled via admin panel checkbox, no code changes needed.

### Q: How does Custom_Push differ from Jenkins/GitLab CI?

Jenkins/GitLab CI/Gitea Actions/GitHub Actions are pull-based CI where Devops-Glue calls CI APIs to trigger builds and fetch status. Custom_Push is push-based CI where user CI pushes status to Devops-Glue. Both can be enabled simultaneously (orthogonal design): `build_mode` controls pull-based CI, `custom_push_enabled` independently controls push-based CI.

### Q: Why doesn't Custom_Push store build logs?

Because Devops-Glue cannot verify the authenticity of build results, logs as evidence must be held by the executor (user CI). Devops-Glue only stores `log_url` pointers and proxies log content, ensuring evidence chain trustworthiness.

### Q: Why must pipeline_iid be an integer?

To align with existing `ci_pipeline_artifacts` table constraints, `pipeline_iid` must be an integer type. User CI must provide a unique integer build ID. Duplicate reports with the same `(job_name, pipeline_iid)` overwrite (UPDATE) the existing record.

### Q: How to configure Custom_Push?

`settings.php` comes with `CustomPushBuildProvider` configured by default, ready out of the box. Enable via admin panel checkbox. Custom variables (like `env`) are declared in the `variables` array in `settings.php` and automatically displayed on the frontend.

---

## Mapping Management

### Q: What is a "mapping"?

A mapping is the relationship between a Jenkins Job / GitLab CI project, a Git repository, and a Harbor registry. The core table is `ci_job_git_map`, editable through the admin UI.

### Q: What do I need to fill in when manually adding a mapping?

| Required | Description |
|---|---|
| Job Name | Jenkins job name or GitLab CI full project path |
| Git Platform | gitlab / github / gitee / gitea |
| Build Provider | jenkins / gitlab_ci |
| Git Remote URL | Repository HTTP/SSH address |
| Git Repo Path | e.g., `tools/my-project` |
| Registry Repository | Format `team/project/image` (at least two path segments) |

### Q: What does "Auto Discover" do?

Scans all projects for the currently enabled CI sources, auto-extracts Git repository information, and imports them into `ci_job_git_map` with one click.
- **Jenkins**: scans all Jobs, parses SCM configuration to extract Git info
- **GitLab CI**: scans all project repositories via GitLab API
- **Gitea Actions**: scans all accessible repositories via Gitea API

### Q: Can't find a matching mapping for a project?

- Verify `job_name` or `current_path` exactly matches the actual value
- Verify the mapping status is `active`
- Verify `build_mode` is correct (e.g., with only `jenkins` enabled, mappings with `build_provider=gitlab_ci` are filtered out)

### Q: Why don't mapping changes take effect immediately?

The mapping list has a 30-second cache (`ci_cache` table, key=`map_list_{enabled-set}`). Wait 30 seconds for auto-refresh; the cache is also invalidated automatically on any mapping change.

### Q: Duplicate entries appear in "Auto Discover" when multiple CIs are enabled?

With multiple CI sources enabled, the same repository may be discovered under several sources (e.g. Jenkins and Gitea Actions). Only one entry stays "active" — the same repository is deduplicated by normalized remote (host + path, port ignored). After enabling one entry, the others for that repository are auto-hidden; reverting to "pending" status shows them again. This is expected behavior.

### Q: What is the "pending" mapping status?

Mappings imported by Auto Discover start in "pending" and must be manually activated (status becomes `active`) before they are used by the API and homepage. Manually added mappings can be activated directly.

### Q: Do I need to fill in the `api_version` mapping field?

No. `api_version` is metadata only; it does not affect actual API routing (routes are hardcoded in each Service). You can omit it.

---

## Authentication & Permissions

### Q: What are the default credentials?

`app.env` values for `ADMIN_USER` / `ADMIN_PASSWORD`. The user is created automatically on first boot and written to the `ci_admin_users` table; thereafter the DB takes precedence.

### Q: Login always returns 401?

The password in `app.env` and the password in `ci_admin_users` table are out of sync.

**Solution:**
- Reset via an offline patch — contact the author to obtain it
- Or change the password through the admin panel (if you can still log in)

### Q: How to obtain and renew tokens?

The login endpoint `POST /api/admin/login` returns a 64-character hex token valid for 24 hours. Re-login after expiration. Changing the password invalidates all existing tokens.

### Q: What roles are available?

The system uses role-based access control (RBAC). **Everything is data-driven: permission keys, implied rules and system roles are stored in the DB and manageable from the admin UI.** Two built-in system roles are seeded:

| Role | Type | Editable | Description |
|---|---|---|---|
| `super_admin` | System | No | Wildcard `'*'` — full access to all CI and CD features, including user and role management |
| `viewer` | System | No | Read-only access to build records, logs and CD build / monitor / approval views |

All other roles are custom roles created by administrators. `ci.system-setup` (System Setup page) is **super-admin-only**: its checkbox is hidden in role forms for non-super-admins, updates from them preserve existing permissions they cannot manage, and they cannot grant it. Checkboxes derived from a `ci.system-setup` permission already held by the role are disabled with a hint that they follow the System Setup permission.

### Q: How are permissions organized?

`AppConfig::DEFAULT_PERMISSIONS` seeds **44 built-in permissions**: **25 CI** and **19 CD**, each with an optional parent key for the two-level menu hierarchy.

**CI (25 permissions)** cover user/role management (`ci.users.*`, `ci.permissions.*`), mapping and platform editing (`ci.mapping.edit`, `ci.platform.edit`, `ci.mode.edit`, `ci.discover`, `ci.trigger`), build records (`ci.build-records.*`), log center (`ci.logs`, `ci.operation-logs`, `ci.deploy-logs`, `ci.api-logs`), and the System Configuration menu (`ci.settings`, with sub-permissions `ci.system-setup`, `ci.platform-config`, `ci.system`):
- `ci.settings` (System Configuration) is the top-level menu permission
- `ci.system-setup` (System Setup) implies only its parent `ci.settings`, and is super-admin-only
- `ci.platform-config` (Platform Management) and `ci.system` (Data Management) each imply `ci.settings`

**CD (19 permissions)** cover `cd.build-manage`, `cd.deploy-manage` (+ `cd.deploy.single` / `cd.deploy.docker` / `cd.deploy.k8s`), `cd.server-manage`, `cd.webshell`, `cd.deploy-record`, `cd.image-registry`, `cd.resource-monitor` (+ 4 `cd.monitor.*`), `cd.notification-manage` (+ `cd.bot`, `cd.webhook`), `cd.approval-center` and `cd.deploy.approve`.

**26 built-in implied rules** are seeded from `AppConfig::IMPLIED_PERMISSIONS`. Adding a new permission can be done two ways:

- **Recommended (no code):** Admin UI → Permission Registration → fill in `perm_key` + `description` + `parent_key` → on Implied Rules page add the needed child→parent rule → done, not a single line of code changed
- **Persistent seed (with code):** Update `DEFAULT_PERMISSIONS` + `IMPLIED_PERMISSIONS` in `AppConfig.php` + i18n `role.perm_{key}` (dots become underscores) in both `lang/*/messages.php`, restart backend for auto-UPSERT

### Q: What are "implied permissions"?

Implied rules live in the dedicated `ci_implied_rules` table (`source_key` → `target_key`), meaning "having A automatically grants B". Two directions are in use:

- ✅ **Child → Parent**: e.g. having `ci.platform-config` grants `ci.settings` so the parent menu is shown; having `cd.bot` grants `cd.notification-manage`
- **Business associations**: e.g. `cd.build-manage` → `ci.trigger`, `ci.mapping.edit` → `ci.build-records.pull`

In the role form, checking a permission expands only its implied keys and their parent menus, never other sub-permissions of those menus; unchecking a sub-permission reclaims parent/implied permissions no longer supported by other selected keys.

**Built-in implied rules (26)** are seeded with the system and cannot be deleted (shown with 🔒). `AppConfig::OBSOLETE_IMPLIED_RULES` lists retired rules (including ~~`ci.system-setup → ci.platform-config`~~ and ~~`ci.system-setup → ci.system`~~, removed in v2.11.8) that seed synchronization prunes from the DB. Only rules added by a user via the Implied Rules page can be deleted.

### Q: What does the "Type" column (Built-in / Registered) in the permission list mean?

Permissions fall into two categories:

- **Built-in**: seeded by the system (`AppConfig::DEFAULT_PERMISSIONS`), required for the system to run, and **cannot be deleted** (shown with 🔒 and no delete button).
- **Registered**: added dynamically via "Permission Management → Permission Registration", and **can be deleted** (requires the `ci.permissions.register` permission on the current account).

### Q: Why is the "Registered At" column empty (`—`)?

Built-in permissions are written by the seed data and have no registration time (`created_at` is empty), so they show `—`. Only permissions added via "Permission Registration" have a real registration time. Re-registering the same permission key only updates the description/parent key and preserves the first registration time.

### Q: Why can't I see the delete button on a permission?

Both conditions must be met: ① the permission is "Registered" (built-in permissions cannot be deleted); ② the current account has the `ci.permissions.register` permission. Without it, even calling the delete endpoint directly returns 403.

> Deleting a registered permission cascades and cleans up related records in `ci_role_permissions` and `ci_implied_rules`.

### Q: How to create a custom role?

1. Log in with an account that has `ci.users.manage_admin` (typically `super_admin`)
2. Go to "Role Management"
3. Click "Create Role", enter a role name and description, check the permissions you want to grant
4. Save — the backend **auto-expands implied permissions** before writing; the role appears immediately in the role list and user creation dropdown
5. Super-admin updates replace the role's permission set with the submitted `permissions` array (even empty); non-super-admin updates preserve existing permissions they cannot manage and cannot grant `ci.system-setup`

### Q: Why can't I edit or delete the super_admin role?

`super_admin` is a system role (`is_system=1`). System roles:
- Cannot be edited or deleted from the UI (locked with a padlock icon)
- Have `'*'` as their permission set (always includes all permissions — no need to list every key)
- Their description is seeded into `roles.description` (`Super Admin` / `Read-only`) as the display name for CD; Glue's UI renders the system role name via i18n (`user.role_super_admin`)

### Q: Why does a role show `user.role_xxx` instead of a readable name?

The display name for system roles comes from i18n translation keys (`user.role_{name}`). If you see a raw key like `user.role_builder`, it means the translation is missing. Add the corresponding key in `lang/zh_CN/messages.php` and `lang/en/messages.php`. Custom roles use their `description` field from the database.

> **Permission display names** follow the same pattern: the permission picker reads Chinese labels from the `role.perm_{key}` (dots → underscores) i18n key. For permissions dynamically registered via Admin UI's "Permission Registration", the `description` field is used first, then falls back to the raw key if the i18n entry is missing.

### Q: What is `/api/admin/me/permissions`?

`GET /api/admin/me/permissions` returns the current user's role and permission list. It only requires a valid Bearer token — **no admin privileges needed** (this is exactly how the CD frontend retrieves permissions).

Response format:
```json
{
  "role": "deployer",
  "permissions": ["ci.trigger", "cd.build-manage"]
}
```

For `super_admin`, `permissions` is `"*"` (wildcard meaning all permissions). **For all other roles, the returned array is already the final implied-expanded set** — callers can just use `includes()`, no client-side expansion needed.

### Q: How does CD check user permissions?

The CD frontend calls `GET /api/admin/me/permissions` to get the current user's permissions, then checks if a given permission key is present. For example:
```js
var perms = await fetch('/api/admin/me/permissions').then(r=>r.json());
if (perms.permissions === '*' || perms.permissions.includes('cd.deploy.k8s')) {
    // show K8S deploy button
}
```

For CI's own admin panel (`admin.html`), the built-in helper `hasPermission('xxx')` does the same check.

### Q: CD added a new menu. What must I do to bring it under permission management?

**No code changes required.** As `super_admin`, just do two steps in the Admin UI:

1. **Permission Registration** → fill `perm_key` (e.g. `cd.your-new-menu`) + `description` + `parent_key` (for level-2 menus, point to the level-1 parent key)
2. **Implied Rules** → if it has a parent menu, add one rule `source_key=cd.your-new-menu, target_key=<parent_key>` (child→parent direction)

After that, the new permission appears in Role Edit screens and you can assign it to any role. Only when you also need a persistent DB seed or Chinese display label do you need to touch the code.

### Q: How to create a new admin account?

1. Log into the admin panel with a super_admin account
2. Go to "User Management" → "Create User"
3. Enter username, password, select a role
4. Only `super_admin` can manage users and roles

### Q: Can't access Swagger UI (/api/docs)?

The `/api/docs` UI page is served directly and embeds its own login form when no credentials are present; the OpenAPI spec (`/api/openapi.json`) and Try-it-out requests require authentication (`ADMIN_USER` / `ADMIN_PASSWORD`).

---

## Harbor & Security Scanning

### Q: What's the scan-sync process?

`scan-sync` is the legacy Harbor entry: in addition to the base write-back it reads the Harbor scan report. Both `scan-sync` and `registry-sync` share one write-back implementation (`RegistrySyncService`) and differ only in whether scan results are read. Scanning is supplied by the registry: Harbor supports it, `registry:2` does not — for a `registry:2` connection use `registry-sync`.

1. **Validate** mapping and registry repository from `ci_job_git_map` (canonical resolution, same row as build/commit-status)
2. **Verify** tag against the registry tag list (if the registry is reachable); a mismatch only logs, it does not block the audit record
3. **Parse** pipeline identity: `pipeline_iid` + `sha` from request body, or fallback to latest CI pipeline
4. **Check `ci_status`** (required, no legacy compatibility): `success` / `failed` / `running` — gates the artifact write (the audit record is ungated and always written)
5. **Fetch scan report** (only when the registry supports scanning, i.e. Harbor): `success` = clean, `failed` = vulns, `pending` = scan not enabled; otherwise `scan_state` in the response stays `unknown`
6. **Write commit status** to Git platform (if Git provider registered): state mirrors the scan conclusion; when there is no scan conclusion (registry:2 or scan unavailable) it derives from `ci_status` (`success`→success, `running`→pending, `failed`→failed)
7. **Record** (the artifact write is gated, the audit record is not):
   - `ci_pipeline_artifacts`: **only when `ci_status=success`** (failed/running pipelines must not produce deployable artifacts, so they can never be projected as a successful push)
   - `ci_security_checks`: **every `ci_status` is written** (the audit trail must not be lost — same as the commit-status endpoint) — `writeback_status=success` marks the push fact (`ci_status=success`), `skipped` marks a CI that did not succeed (`failed` / `running`: recorded for audit, never counted as a push); `state` / `description` (Harbor conclusion) and `writeback_message` (`ci_status` + commit-status result + artifact write status) are stored alongside

Three dimensions are independent:
| Dimension | Value | Meaning |
|---|---|---|
| `writeback_status` (security_checks column) | `success` / `skipped` | `success` = push fact (tag + repository received and `ci_status=success`); `skipped` = audit-only record for a CI that did not succeed (failed/running) — no artifact, never projected as a push. The projection only trusts `success` |
| `scan_state` (API response field) | `success` / `failed` / `pending` / `unknown` | scan conclusion (unknown when scanning is unavailable); stored in the audit record's `state` / `description` / `writeback_message` |
| `ci_status` (writeback_message prefix) | caller-supplied | CI pipeline final outcome; gates artifact write |

### Q: Deploying a standard `registry:2` (no scanning) — how do I write the tag back after CI pushes the image?

Call `POST /api/build/{path}/registry-sync` with `ci_status` (required), `tag` (optional), and `pipeline_iid` + `sha` supplied together. It performs the base write-back only — tag validation, `ci_pipeline_artifacts`, the audit record and the commit status — and does not read scan results. Do not call `scan-sync` for this case: there is no scan result to read. If `tag` is omitted, the first tag from the registry's tag list is used — for Harbor that is the most recently pushed tag, for `registry:2` the order is not defined, so prefer supplying `tag` explicitly.

### Q: On a `registry:2` deployment, how do I list the projects / repositories / tags in the image registry?

Use `/api/registry/*` (scope `registry.read` — tokens that already hold that scope keep working; since v2.11.4 the **CD service credential includes `registry.read` by default**, and existing credentials are healed on the first bootstrap after upgrading). It is registry-type agnostic — Harbor and `registry:2` both work:

```bash
curl "http://URL/api/registry/projects" -H "Authorization: Bearer $TOKEN"
curl "http://URL/api/registry/mycode/repositories" -H "Authorization: Bearer $TOKEN"
curl "http://URL/api/registry/mycode/repositories/<short-name>/tags" -H "Authorization: Bearer $TOKEN"
```

- The project list is derived from `/v2/_catalog`: when that endpoint is disabled on the registry (the default in most production setups) you get `500` + `i18n_key` + `params` (unless `API_ERROR_MESSAGE_COMPAT` is enabled, in which case `message` is also included); in that case query tags directly by full repository name.
- Repository names come back as **short names with the project prefix stripped** (same convention as `/api/harbor`); when a short name contains `/` (e.g. `a/b` for `mycode/a/b`) it must be double-encoded as `%252F`.
- Tag order is decided by the registry (only Harbor puts the most recently pushed tag first); do not rely on the order when you need the newest tag.
- `/api/harbor/*` still supports Harbor only (scan trigger / scan report are Harbor features) — use `/api/registry/*` on a `registry:2` deployment.

### Q: scan-sync reports "tag not found in the image registry"?

- Verify the tag was actually pushed to the image registry
- Tag names in the registry are case-sensitive
- If the registry is unreachable, the system downgrades and passes through (doesn't block CI)

### Q: What's the registry repository format?

`registry_repository` must be a path with at least two segments separated by `/` (for example `team/project/image`). It must not contain a scheme, host name or port. A value that does not match the format returns 400.

### Q: Harbor scan shows "pending"?

Possible causes:
- Harbor has no vulnerability scanner configured (Trivy, Clair, etc.)
- Scan is in progress
- Harbor service is unreachable

### Q: What security scans are supported besides Harbor scanning?

Through the Commit Status endpoint (`POST /api/build/{path}/commit-status`), any scan step in CI pipeline can write results back:

- **Secret scanning**: Gitleaks, TruffleHog (context: `secret-scan`)
- **SAST**: SonarQube, Semgrep (context: `sast`)
- **Dependency scanning**: Trivy, Snyk (context: `sca`)
- **IaC auditing**: Checkov, tfsec (context: `iac-audit`)

All scan records are stored centrally in the `ci_security_checks` audit table.

> **Asynchronous write-back since v2.11.6**: calling `commit-status` only enqueues a job and returns 202 immediately; the status badge on the Git platform usually appears within seconds (≤10s). CI scripts no longer fail because of a slow Git platform. To confirm the final result, check the "Write-back" column on the Security Audit page or the Git platform directly.

### Q: What does the "Write-back" column on the Security Audit page show?

It records the result of each Commit Status write-back:

| Status | Meaning |
|---|---|
| `success` | Write-back succeeded |
| `failed` | Write-back failed |
| `skipped` | Write-back skipped |
| (empty) | Historical record / unknown |

The result is stored in the `writeback_status` / `writeback_message` fields of `ci_security_checks` and shown on the "Security Audit" page. A failed write-back does not block the CI flow (it degrades and passes through).

> **A job in the queue but no audit record?** Audit rows are written **only by the background worker after it calls the Git API**. A job still `pending` (worker has not touched it), or one created directly via Repository methods by a script (bypassing the worker), has no audit record. Queue `status=failed` (waiting for backoff retry) and audit `writeback_status=failed` (a historical failed attempt) are **not the same thing** — see Technical Guide §5.7.1.

### Q: What fields does a security audit record contain?

The `ci_security_checks` table records: `project`, `sha` (commit), `check_type` (scan type, defaults to `context`), `state` (result status), `context` (check name, e.g. `harbor-scan` / `secret-scan` / `sast` / `sca` / `iac-audit`), `description`, `tag`, `writeback_status` (write-back result), `writeback_message`, `pipeline_id`, `pipeline_key`, and `created_at`.

### Q: The "Status / Write-back" column shows English keys instead of Chinese?

This was an i18n gap in earlier versions, fixed in v2.5.1 (now translated lazily at render time). If you still see English keys, confirm your version is ≥ v2.5.1.

---

## Database & Performance

### Q: What to note when changing table structures?

⚠️ When adding a table or column, update all the locations below, and **bump `APP_VERSION` every time** — it marks this version's schema changes; `schema_version` in `ci_app_settings` records the version already applied to the current database, and the migration runs only when the two differ.

**Adding a new table** (e.g., `ci_new_table`):
1. `config/AppConfig.php` → add a `TABLE_NEW_TABLE = 'ci_new_table'` constant
2. `src/Service/Database.php` → add `CREATE TABLE IF NOT EXISTS` in `ensureTables()`, referencing the constant
3. `database/mysql_init.sql` + `database/sqlite_init.sql` → add the same `CREATE TABLE` statement
4. Bump `APP_VERSION`

**Adding a new column**:
1. `src/Service/Database.php` → add a line to the `$columnMigrations` map in `ensureTables()` (idempotently back-fills existing databases)
2. Keep the table's `CREATE TABLE` in `ensureTables()` and both `.sql` init scripts in sync (fresh databases)
3. Bump `APP_VERSION`

> Note: `$columnMigrations` is the single source for back-filling columns on existing databases (`columnExists` → `ALTER ADD COLUMN`); `CREATE TABLE` and the init scripts only serve fresh databases. Column types are resolved per driver (`$VARCHAR` / `$TS_TYPE`, etc.).

### Q: I clicked "Sync Schema" but nothing happened — can it change column types or drop columns?

No, by design. The **🔧 Sync Schema** button on the "System Configuration → Data Management → 🗄️ Database" card (equivalent to `php cli/migrate.php`) is **idempotent and additive plus legacy cleanup only**: missing tables via `CREATE TABLE IF NOT EXISTS`, missing columns via `$columnMigrations` (`columnExists` → `ALTER ADD COLUMN`), missing indexes, the retired legacy table dropped, the built-in permission/role seed refreshed, and `schema_version` marked current once `verifySeed()` passes. It **never** renames or drops columns and never changes column types or primary keys — so after changing a column type, dropping a column or changing a primary key, clicking the button changes nothing. The button is not broken.

Such changes are a "manual migration": **stop the service → back up (the "Back up database" button or `cli/backup-db.php`) → run the SQL with database tools → run `php cli/migrate.php` (or click the button) to re-verify**, then check that the Schema status on the "System Configuration → Data Management" page is back to "current" (or read `schema_current` from `GET /healthz`).

### Q: "Sync Schema" says the database account lacks DDL privileges — what now?

It means the application's own database account has no `CREATE` / `ALTER` privileges (very common in `DB_AUTO_MIGRATE=false` minimal-privilege deployments, where the app account only gets DML). The button answers **409** instead of a vague "migration failed", and there are two ways out:

- Run `php cli/migrate.php` with an account that has DDL privileges (recommended; ideally a step in your deployment pipeline); the **read-only pre-check needs no DDL privileges** — any account can run `php cli/migrate.php --dry-run` first to see which tables/columns would be added (nothing is written; exit codes 0 = nothing to do, 2 = migration needed);
- Or temporarily set `DB_AUTO_MIGRATE=true` and restart once (auto-migrate mode runs DDL with the app account, which only works if that account was granted database-level `ALL`).

### Q: `/healthz` returns `status: degraded` or `schema_current: false` — what does that mean?

- **HTTP 200 + `status=degraded`**: the database **is reachable**, but the schema version is older than the code (`schema_current=false`, e.g. the image was upgraded before the migration ran); when tables really are missing the response also carries a `tables_missing` array (the missing core table names). Running `php cli/migrate.php` or clicking "Sync Schema" restores `ok`.
- **HTTP 503 + `status=degraded`**: the database is unreachable (or core tables are missing so the query fails) — the service really is unavailable.
- **Why a stale version does not return 503**: during a rolling upgrade "new code + old schema" is an expected intermediate state; returning 503 as well would make the load balancer / K8s pull every replica, far more harmful than the degraded state itself. Monitoring should alert on the `status` / `schema_current` fields.
- A pure manual deployment with `DB_AUTO_MIGRATE=false` writes no `schema_version` (the app runs no DDL), so `schema_current` stays `null` (unknown) — the probe deliberately does **not** fall back to `seed_version` (a refreshed seed proves nothing about new business columns): it neither degrades nor falsely claims alignment, even when `seed_version` matches the current version.
- `schema_ahead=true` means the database schema version is **higher** than the code (decided via `version_compare`) = a likely **code downgrade/rollback**; combined with `schema_current=false` it separates "upgraded without migrating" from "the code was rolled back", and the two need different handling (see the next question).

### Q: After upgrading, "Log Center → Deploy Logs" shows "not available / no data" — what now?

- **Read the file log first**: `deploy-log: CD endpoint unavailable, deploy log audit degraded to a placeholder` (written once per process); its context carries `reason` (the HTTP status, the exception message, or `CD_BASE_URL/CD_API_TOKEN 未配置`) and `url` (the endpoint CI expects, `/api/integration/deploy-logs`).
- **Most likely causes**: (1) `CD_BASE_URL` / `CD_API_TOKEN` are unset on the CI side — set them to CD's base URL and the matching inbound token (same value on both sides); (2) the endpoint returns non-200 — e.g. 401 when the token does not match, or 503 with an `error_key` (`errors.cd_not_enabled` / `errors.cd_not_deployed` / `errors.db_unavailable` / `errors.ci_contract_unreachable`) when CD itself cannot serve; (3) CD is unreachable or its response is not JSON. Check CD's own health before concluding there are no deploy records.
- **It may also mean CD was never deployed**: the endpoint simply does not answer, and the page shows the same placeholder — expected behaviour (there are no deploy records to audit), nothing to do beyond configuring `CD_BASE_URL` / `CD_API_TOKEN`.
- **Why it degrades instead of erroring**: deploy-log auditing is a side path, and an unreachable CD must not turn the admin UI into a 500; but so that "endpoint unreachable" is never misread as "CD has no data", the repository writes one warning log on the first failure so operators can locate it at a glance.

### Q: `/healthz` or the admin "System Info" reports a "Table Consistency" mismatch (`tables_list_drift`) — what now?

- **What it is**: the in-code self-check (`Database::schemaListDrift()`, pure reflection, no database involved) found that the `TABLE_*` constants in `AppConfig` and the `Database::schemaTables()` probe list disagree. The most common cause is adding an application table but forgetting to add the matching line to the probe list (the `ci_api_access_logs` omission fixed in v2.8.9 was exactly that); it can also be a hand-written table name in the list (a value that is not a constant).
- **Impact**: **visibility only** — the admin "System Configuration → Data Management → Tables" list shows one table fewer than the real database (or one phantom table more), and the `/healthz` `tables_missing` list cannot notice that table's absence either. Table creation / column back-fill is unaffected (the DDL authority is `ensureTables()`), so the probe only degrades (**still HTTP 200**) instead of pulling traffic; at the same time an error log line is written at bootstrap (once per process), the admin "System Configuration → System Setup → Table Consistency" row names the tables in red, and `cli/migrate.php` prints a warning (exit code untouched).
- **What to do**: it means this instance runs code that differs from what CI verified (an image upgrade or a hand-patched build bypassed the CI gate) — update to a build containing the fix. If you are editing the code locally, add the missing table in `Database::schemaTables()` (or verify the names against `AppConfig`) and run `vendor/bin/phpunit`: it names the missing table immediately.
- **Why the probe never returns 500 and never pulls traffic**: this is a bookkeeping problem, not a data or schema failure; taking the service down over a list typo trades availability away for zero safety. The hard gate lives in the unit test (`DatabaseBootstrapTest::testSchemaProbeListCoversEveryAppOwnedTable`, sharing the same comparison logic as the runtime self-check).

### Q: Startup fails with "RBAC seed partially failed (N items…)" — what now?

It means **at least one row failed while seeding RBAC** (permission definitions / implied rules / system roles / role-permission inserts or pruning). The system deliberately **refuses to start half-broken**: the exception is thrown → the version marker is not advanced → the next boot retries the whole seed (self-healing).

How to diagnose:

1. Search the file log for `seedRbac: partially failed, seed data incomplete` — `sample` carries the first 5 failures (step, key, real error);
2. In "Log Center → Operation Log", filter by action `rbac_seed_failed` (`detail.sample` has the same content; deduplicated for 10 minutes so retries do not spam it).

Typical causes: the table was changed by hand to disagree with the code (a dropped column, an added `NOT NULL`), insufficient database privileges, or a lock timeout. Fix the root cause and restart (or run `php cli/migrate.php`); a successful retry advances the marker normally and leaves a `schema_upgrade` / `schema_init` row in the operation log.

> Why fail-fast instead of "log and continue": a half-seeded RBAC shows up as "a button/endpoint that should be there is missing", which gets investigated as a feature bug for a long time — far harder to pinpoint than a failed startup.

### Q: How do I generate and back up the sensitive-field encryption key `DATA_ENC_KEY`? What if I lose it or need to rotate it?

`DATA_ENC_KEY` is the AES-256-GCM symmetric key (base64-encoded 32 bytes) for `ci_platform_connections` (token/username/password) and `ci_oauth_clients` (secret):

- **Generate**: `php -r "echo base64_encode(random_bytes(32));"` (write it into `config/app.env`, or inject it via orchestration).
- **Missing = fail-closed**: when it is unset, any encrypted write / read errors out; the migration scripts also exit before writing, leaving no "half-encrypted" state behind. Docker's `env-check` **refuses to start** when the key is missing (`docker compose up -d` fails with a prompt to configure it); even if that precheck is bypassed (k8s / bare metal, or the key is removed after startup), `bootstrap()` throws instead of running silently when it finds `enc:v1:` ciphertext in the DB without a key.
- **Must back up**: if the key is lost, the token/secret ciphertext in the DB is **permanently undecryptable** (no back door, no recovery).
- **Same value across replicas**: all web replicas and the worker must use the same key to decrypt the same plaintext.
- **Docker replicas**: with `docker compose up -d --scale web=N`, every web replica and the worker bind-mount the same host `./config/app.env` (read-only), so a single `DATA_ENC_KEY` written there is naturally identical everywhere — do not generate it per container.
- **Kubernetes deployment**: put `DATA_ENC_KEY` into the `devops-glue-app-env` Secret (`config/k8s/devops-glue.yaml` already carries the `CHANGE_ME_DATA_ENC_KEY` placeholder); that Secret is mounted by both the web and worker Deployments, so every Pod naturally reads the same value — do not generate it per Pod, otherwise decrypting the ciphertext fails across replicas.
- **Leaked = everything decryptable**: anyone with the key can decrypt all ciphertext, so keep it separate from the database and never commit it to git.

**Rotating the key**: this release provides no automatic rotation tool. Encryption means "the old key cannot decrypt new ciphertext and the new key cannot decrypt old ciphertext", and the admin panel only returns `*_set` booleans (no plaintext), so before rotating, back up the plaintext first (old env values or an ops ledger). After rotating, the old ciphertext is void — re-enter the values on the "Platform Connections" / "OIDC / SSO Config" page (or re-run the migration scripts) so the new key re-encrypts them.

### Q: Why do all credentials show "decryption failed" after I changed `DATA_ENC_KEY`, and what do I do next?

**Cause**: platform credentials (token/username/password) and OIDC client secrets are encrypted with `DATA_ENC_KEY` (AES-256-GCM, ciphertext prefixed `enc:v1:`) before being stored. GCM provides both confidentiality and integrity, so once the key changes, decrypting old ciphertext with the new key always fails authentication — every credential uniformly reports "decryption failed". **The ciphertext is still in the DB, nothing is lost; the key simply no longer matches.** Likewise, in multi-replica deployments where only some replicas got the new key, you will see "some replicas work, others report decryption failed".

**What to do (pick one, depending on whether the old key is recoverable)**:

- **A. Old key still available (preferred, zero re-entry)**: set `DATA_ENC_KEY` back to the old value (`config/app.env` or the orchestration Secret) and recreate/restart the containers — every credential works again immediately. Then follow the rotation procedure in the previous Q carefully if you still want to rotate.
- **B. Old key lost or definitely retired**: the old ciphertext is permanently undecryptable (no backdoor), so re-enter the values — **no need to wipe the DB or drop tables**, just overwrite:
  1. On "System Configuration → Platform Management / Platform Connections", re-fill each platform's token/username/password;
  2. On "OIDC / SSO Config", re-fill each client secret;
  3. If the old env still holds the plaintext connection values, you can instead re-run `php cli/migrate-platform-connections.php` / `php cli/migrate-oidc.php` to re-import in bulk;
  on save, the values are re-encrypted with the new key and the pages return to normal.
- **Multi-replica must-check**: make sure every web replica and the worker mounts the same key (Docker shares `./config/app.env`; K8s shares the `devops-glue-app-env` Secret), otherwise some replicas will still fail to decrypt after the change.
- **Prevention**: back up the plaintext before rotating (old env values or an ops ledger); keep the key backed up separately from the database — losing it means permanent loss of readability.

### Q: I need to roll back (downgrade) to an older version after an upgrade — how?

First decide whether the old code can run against the current database. Migrations here are **additive only and there are no down scripts** (`ensureTables()` only does `CREATE TABLE IF NOT EXISTS` and `ALTER ADD COLUMN`):

**1. Back up first**: the "Back up database" button or `php cli/backup-db.php --force` (data-only `.sql` inside a zip; restoring is an offline operation — extract the `.sql` and apply it with your database client).

**2. Decide whether an in-place rollback is possible**: did this upgrade include a "manual migration" (changing a column type, dropping a column, changing a primary key, renaming)? (run `php cli/migrate.php --dry-run` for a read-only pre-check first — it shows which tables/columns the old code would add and writes nothing)
- Yes → **it will hard-fail**: the old code's SQL no longer matches the old structure, so you must write reverse SQL by hand and rehearse it (no down script is generated).
- No (only "Sync Schema" / `cli/migrate.php`, purely additive) → an in-place rollback usually works: tables/columns added by the new version **stay** in the database and the old code simply ignores them.

**3. Roll back the code/image** (via the old Docker tag; **do not touch the data volume**). `GET /healthz` will now report `schema_current=false`; use `schema_ahead` for the direction: `true` = the database is newer than the code (i.e. a completed rollback), `false` = the code is newer than the database.

**4. Align the version marker**: run `php cli/migrate.php` (or click "Sync Schema"). Note the two modes differ:
- **auto-migrate mode**: the first request after the rollback (`bootstrap()`) runs `ensureTables()` (seeding in **merge mode**, see step 5) and rewrites the marker back to the old version, leaving a warning in the log (`… seeding in merge mode … run php cli/migrate.php to converge permissions to the old definitions if you plan to stay downgraded`);
- **manual mode**: `schema_version` is not rewritten automatically, so the probe stays `degraded` until you explicitly run the migration.
- **Audit trail (every path, all in the operation log)**: filter by action name in "Log Center → Operation Log":
  - **automatic bootstrap** (no human action): first provisioning `schema_init`, version advanced `schema_upgrade`, **downgrade `schema_downgrade`** — results `success` / `success` / `failure`; `detail` carries `scope` (`schema` = structure + seed, `seed` = seed only) and `seed_mode`;
  - **explicit migration**: both the button and `php cli/migrate.php` record `migrate_schema` (with `from → to`; the CLI previously left **no trace at all** in the UI); if the migration happens in the **downgrade direction** (aligning the marker with old code after a rollback), an **additional `schema_downgrade`** row is written (`detail.channel=explicit_migrate`, `seed_mode=prune`) plus a file WARNING — a plain "migrate_schema success" cannot tell you that the marker was pulled back and permissions were converged to the old definitions;
  - the user is always `system` (operator type `system`); the same transition is recorded **once per 10-minute window** (multi-process startups do not spam it; a bootstrap downgrade and an explicit-migration downgrade **never deduplicate against each other** — merge keeps permissions, prune converges them, different consequences, both must be queryable). A downgrade additionally writes a file WARNING. Occasionally two identical downgrade rows share the same second: that is the race of multiple php-fpm workers bootstrapping concurrently (bounded, harmless).

**5. Review RBAC (nothing is lost, but decide whether to converge)**: during a downgrade the seed automatically switches to **merge mode (add-only)** — permissions the new version granted to system roles (e.g. `viewer`) are **kept**, and mappings the current code expects are added back, so a rollback never silently narrows permissions; new `ci_permissions` / `ci_implied_rules` keys are likewise kept (residual rows, no functional impact); **custom roles are untouched**. If you intend to **stay** on the old version and want permissions converged to the old semantics, run `php cli/migrate.php` (or click "Sync Schema") once — an explicit action always **converges** to the current code definitions (prune).

**6. Spot-check data-level forward compatibility**: new status values / column semantics written by the new version (build status, tag source, scan write-back status, etc.) may be misread by the old code — check by hand and restore from backup if necessary.

**7. CD coordination and front-end cache**: `cd_*` tables and permissions registered by CD via the API are not deleted by a CI downgrade; if CD is newer than CI, confirm the columns CD expects still exist (or downgrade CD too). Hard-refresh the browser if it cached newer front-end JS.

**8. Downgrade impact of the config migration and encryption (v2.10.0)**: `ci_platform_connections` / `ci_oauth_clients` are purely additive tables — the old code simply ignores them, and not rolling them back causes no harm; but the config migration and encryption are both **one-way**. If you deleted the connection keys from `config/app.env` after migrating, downgrading to an old version (which reads only env and not the new tables) cannot read the connections, so platform authentication fails. Therefore **do not rush to delete the env keys after migrating — delete them only once you are sure you won't downgrade**; if they were already deleted, restore them from the original env values before downgrading (non-secret fields like the URL can be read back from the DB; token/secret must be re-entered from your ops ledger).

> In one line: **additive migrations usually make an in-place rollback feasible, and a downgrade never revokes permissions the new version granted (merge seeding); still watch out for the old code misreading data written by the new version, a rollback after a manual structural change requires reverse SQL first, and since v2.10.0 remember the connection config is migrated to the DB with one-way encryption — don't rush to delete the env keys after migrating.**

### Q: What data is cached and for how long?

| Cache Item | TTL |
|---|---|
| Mapping list (`map_list_{mode}`) | 30 seconds |
| Admin Token (`admin_token_{token}`) | 24 hours |
| Harbor API version detection (`harbor_api_version`) | 1 hour (stable result); 120 seconds (unstable result) |

### Q: A new admin feature is missing after an upgrade (e.g. "Migration Mode" stays `-`)?

The browser has a strongly cached copy of the old JS/CSS. Before v2.8.9, nginx served `/assets/*.js|css` with `expires 30d` + `Cache-Control: public, immutable`, and asset filenames carry no content hash — so after upgrading the image, `admin.html` and the API are new while the browser still runs the old `system.js`, leaving the **"Migration Mode" row under System Configuration → System Setup at its inline placeholder `-`** (the old JS has no rendering code for it). Any other new front-end feature is equally invisible.

v2.8.9 fixes this in two layers: JS/CSS are served with `no-cache` (revalidated on every request, 304 when unchanged), and every asset URL in the templates carries `?v={{APP_VERSION}}` (a new URL per release, so the new file is fetched directly). **If you cached the assets during an older release, one manual hard refresh (Ctrl+F5) is enough**; upgrades no longer need it afterwards.

Troubleshooting: open the browser dev tools → Network and check the `Cache-Control` of the `system.js` response. If it still says `public, immutable` with an `Expires` 30 days out, you are either hitting a not-yet-expired cache entry (hard refresh once) or still running the old nginx config (the `nginx` container mounts the copy from your **deployment directory** — check which path with `docker inspect devops-glue-nginx --format "{{range .Mounts}}{{println .Source}}{{end}}"`; after fixing the right file, `docker exec devops-glue-nginx nginx -s reload` applies it — no image rebuild needed).

### Q: Health check `/api/health` is slow?

The default timeout for external services is 3-5 seconds. Slow external services can make the overall health check exceed 3 seconds.

**Solution:**

- Switch to `GET /api/health/static` (login token required; API tokens get 403): it performs no external probing and returns stats and system info in milliseconds. The admin panel renders these non-probe cards first, then waits for the detailed `/api/health` results.
- Check network connectivity and verify all configured `BASE_URL` values are reachable; failed probes retry once automatically, so transient hiccups won't immediately mark the service degraded.

### Q: MySQL connection fails / Access denied?

- Verify `DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASS`, `DB_NAME` are correct
- Ensure the MySQL user has table creation privileges (when `DB_AUTO_MIGRATE=true`)
- In Docker, note that `127.0.0.1` inside the container points to the container itself, not the host

### Q: "Table not found" error, or unable to log in after setting `DB_AUTO_MIGRATE=false`?

`DB_AUTO_MIGRATE=false` and the init scripts were never run: this mode does not create tables, so the login endpoint fails with a 500 while applying seed data because the tables are missing (`php cli/db-init.php` prints the exact cause and the next step). Three ways out:

1. Run `database/mysql_init.sql` or `database/sqlite_init.sql`;
2. Use an account with DDL privileges to run `php cli/migrate.php` (it ignores `DB_AUTO_MIGRATE` and can build an empty database in one shot);
3. Or set `DB_AUTO_MIGRATE=true` and let the app create the tables.

Note: re-running `database/*.sql` cannot add new columns to **existing** tables (the scripts contain only `CREATE TABLE IF NOT EXISTS`) — after an upgrade, use option 2.

---

## Git Platform Integration

### Q: How is git_platform auto-detected?

The domain from the `git_remote` URL is matched against keywords (gitlab, github.com, gitee.com, etc.). If auto-detection fails, manually specify `git_platform` in the mapping.

### Q: Which Git platforms are supported?

GitLab, GitHub, Gitee, Gitea, with support for custom extensions.

### Q: How to integrate a self-hosted GitLab/Gitea?

On the admin "System Configuration → Platform Management → Platform Connections" page, fill in the platform's URL and token (stored in the `ci_platform_connections` DB table; sensitive fields are AES-256-GCM encrypted).

Set `git_platform` to `gitlab` or `gitea` in the mapping.

### Q: Why doesn't Gitee support Commit Status?

Gitee's public API does not support the Commit Status endpoint (returns 405). Consider Gitee Enterprise or another platform for this feature.

### Q: When does `DEFAULT_GIT_PLATFORM` take effect?

When the `git_remote` URL cannot be recognized by any registered Provider, it falls back to `DEFAULT_GIT_PLATFORM`.

### Q: What does "Git 运行时连通性" (Git Runtime Health) actually monitor?

The health check panel displays **Git runtime connectivity**, not integration health. It answers one narrow question: "can the system reach the API endpoints of the Git platforms currently referenced by existing mappings?"

The check flow:

```
ci_job_git_map.git_platform (e.g., "gitee")
        ↓
Config match → api_base_url (e.g., "https://gitee.com/api/v5")
        ↓
HEAD request → HTTP 200 = reachable
```

**What it checks:** Network connectivity to the Git platform API endpoint.

**What it does NOT check:**
- Token validity / authentication status
- Whether the actual repository exists
- Whether webhooks are properly configured
- Whether Jenkins can clone the repository

The three possible statuses:

| Status | Meaning | Display |
|---|---|---|
| `null` (no mapping references any platform) | No runtime reference — skip check | ⚪ 无运行时引用 |
| `true` (HEAD succeeds) | API endpoint is reachable | ✅ API 可达 |
| `false` (HEAD fails) | API endpoint is unreachable | ❌ API 不可达 |

If no `ci_job_git_map` records reference a Git platform, the check is skipped with "无运行时引用 / No Runtime Reference" — this does **not** mean the platform is unconfigured, only that no mapping is currently using it.

---

## Internationalization (i18n)

### Q: How to switch languages?

- **UI**: Language selector in the top-right corner (`中文 / English`)
- **URL parameter**: `?lang=zh_CN` or `?lang=en`
- **Browser**: Auto-detects the `Accept-Language` request header
- **Storage**: Frontend remembers the choice via `localStorage('dg_lang')`

### Q: Which languages are supported?

Chinese (`zh_CN`) and English (`en`).

### Q: How to add a new language?

Using Japanese (`ja_JP`) as an example, you need to modify 4 places:

**1. Register the language in the backend — `src/Service/I18nService.php`**

```php
// In loadResources(): which locale directories to load
$locales = ['zh_CN', 'en', 'ja_JP'];

// In getAvailableLocales(): available locales list
return ['zh_CN', 'en', 'ja_JP'];

// In detectLocale(): URL param ?lang= whitelist
if (in_array($queryLang, ['zh_CN', 'en', 'ja_JP'])) {

// Accept-Language auto-detection (optional): add in detectLocale()
if ($lang === 'ja') return 'ja_JP';
```

**2. Create the language file — `lang/ja_JP/messages.php`**

Copy the full structure of `lang/zh_CN/messages.php` and translate the values into Japanese. **Keys must be identical to the Chinese/English versions** — otherwise `__.t(key)` on the frontend returns the raw key (no fallback to Chinese).

**3. Register the language mapping in the frontend — `public/assets/i18n.js`**

```js
const LANGS = { 'zh-CN': 'zh_CN', 'en': 'en', 'ja': 'ja_JP' };
```

The key is the frontend language identifier (e.g., `ja`), the value is the backend locale directory name (e.g., `ja_JP`).

**4. Add the option to page language selectors — 3 HTML templates**

In each page's language `<select>`, add:

```html
<option value="ja">日本語</option>
```

Pages to modify:
- `templates/admin.html` — login page + top bar (2 places)
- `templates/index.html` — landing page
- `templates/swagger.html` — OpenAPI docs (has its own `switchLang()` function, needs separate handling)

> **Note:** `swagger.html` uses its own `switchLang()` + `data-t` attribute system, not `__.i18n`, so it must be handled separately. The `/api/i18n/{locale}` route takes a dynamic parameter, so new locales are automatically available — no route changes needed.

### Q: Does i18n affect the API?

No. API responses always return raw data. i18n only affects the frontend UI and controller error messages.

---