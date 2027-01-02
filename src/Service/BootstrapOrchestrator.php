<?php

declare(strict_types=1);

namespace App\Service;

/**
 * 由原 Database 拆分出的「BootstrapOrchestrator」职责。
 */
class BootstrapOrchestrator
{
    private \PDO $pdo;
    private SchemaMigrator $migrator;
    private RbacSeeder $seeder;
    private DataRepairer $repairer;
    private DistributedLock $lock;
    private bool $schemaListDriftLogged = false;

    public function __construct(\PDO $pdo, SchemaMigrator $migrator, RbacSeeder $seeder, DataRepairer $repairer, DistributedLock $lock)
    {
        $this->pdo = $pdo;
        $this->migrator = $migrator;
        $this->seeder = $seeder;
        $this->repairer = $repairer;
        $this->lock = $lock;
        $this->schemaListDriftLogged = false;
    }

    public function bootstrap(): void
    {
        $autoMigrate = Database::isAutoMigrateEnabled();
        $versionKey  = $autoMigrate ? Database::SCHEMA_VERSION_KEY : Database::SEED_VERSION_KEY;
        $recorded    = $this->migrator->recordedVersion($versionKey);
        $seedMode    = Database::SEED_MODE_PRUNE;
        $seeded      = false;

        if (! $this->migrator->isVersionCurrent($recorded)) {
            $seedMode = $this->migrator->isVersionAhead($recorded) ? Database::SEED_MODE_MERGE : Database::SEED_MODE_PRUNE;
            $this->lock->runExclusively($versionKey, function () use ($autoMigrate, $seedMode, $recorded): void {
                $key = $autoMigrate ? Database::SCHEMA_VERSION_KEY : Database::SEED_VERSION_KEY;
                if ($this->migrator->isVersionCurrent($this->migrator->recordedVersion($key))) {
                    return;
                }
                if ($autoMigrate) {
                    // 避免“新旧表并存”导致旧表回收被跳过；ci_cache 已由 runExclusively 预建，此处幂等兜底
                    $this->migrator->ensureTables($seedMode);
                    $this->lock->ensureCacheTable();
                } else {
                    $this->seeder->seedRbac($seedMode);
                }
                $this->repairer->healCdServiceTokenScopes($this->pdo);
                $this->repairer->migrateScopeHarborReadToRegistryRead($this->pdo);
                if ($autoMigrate) {
                    $this->migrator->reconcileColumns($this->pdo, false);
                }
                $this->seeder->seedAdmin();
                $this->seeder->verifySeed();
                $this->logSchemaListDriftIfAny($this->pdo);
                if ($autoMigrate) {
                    $this->migrator->markSchemaCurrent();
                    $this->migrator->noteVersionTransition(Database::SCHEMA_VERSION_KEY, $recorded, $seedMode, 'schema');
                } else {
                    $this->migrator->markSeedCurrent();
                    $this->migrator->noteVersionTransition(Database::SEED_VERSION_KEY, $recorded, $seedMode, 'seed');
                }
            });
            $seeded = true;
        }

        $this->syncBuiltinRbac($versionKey, $seeded);
        $this->seeder->seedOidcConfigFromEnvIfEmpty();
        $this->assertDataEncKeyPresent($this->pdo);
        $this->warnDeprecatedEnvKeys();
        $this->warnOidcSigningKeyIssues();
    }

    private function syncBuiltinRbac(string $versionKey, bool $seeded): void
    {
        $hash = sha1((string)json_encode([
            \App\Config\AppConfig::DEFAULT_PERMISSIONS,
            \App\Config\AppConfig::IMPLIED_PERMISSIONS,
            \App\Config\AppConfig::DEFAULT_ROLES,
            \App\Config\AppConfig::DEFAULT_ROLE_DESCRIPTIONS,
            \App\Config\AppConfig::DEFAULT_SYSTEM_ROLES,
        ], JSON_UNESCAPED_SLASHES));
        if (Database::readAppSetting($this->pdo, Database::BUILTIN_RBAC_HASH_KEY) === $hash) {
            return;
        }
        $this->lock->runExclusively($versionKey, function () use ($hash, $seeded): void {
            if (Database::readAppSetting($this->pdo, Database::BUILTIN_RBAC_HASH_KEY) === $hash) {
                return;
            }
            if (! $seeded) {
                $this->seeder->seedRbac(Database::SEED_MODE_MERGE);
            }
            Database::writeAppSetting($this->pdo, Database::BUILTIN_RBAC_HASH_KEY, $hash);
        });
    }

    private function warnDeprecatedEnvKeys(): void
    {
        $deprecated = [

            'GITLAB_BASE_URL', 'GIT_BASE_URL', 'GITLAB_TOKEN', 'GIT_TOKEN',
            'GITHUB_BASE_URL', 'GITHUB_TOKEN',
            'GITEE_BASE_URL', 'GITEE_TOKEN',
            'GITEA_BASE_URL', 'GITEA_TOKEN',
            'HARBOR_BASE_URL', 'HARBOR_USER', 'HARBOR_PASSWORD',
            'JENKINS_BASE_URL', 'JENKINS_USER', 'JENKINS_TOKEN',

            'OIDC_ISSUER', 'OIDC_ID_TOKEN_TTL',
            'JENKINS_OIDC_SECRET', 'JENKINS_OIDC_REDIRECT_URI',
            'CD_OIDC_SECRET', 'CD_OIDC_REDIRECT_URI', 'CD_OIDC_SYSTEM',
        ];
        $leftover = [];
        foreach ($deprecated as $key) {
            if (trim(\App\Support\EnvFileLoader::envVal($key, '')) !== '') {
                $leftover[] = $key;
            }
        }
        if ($leftover === []) {
            return;
        }

        $cdStillReads = array_values(array_intersect($leftover, ['CD_OIDC_SECRET', 'CD_OIDC_REDIRECT_URI']));
        $deletable    = array_values(array_diff($leftover, $cdStillReads));

        Database::warnOnceOnStateChange(
            'deprecated_env_keys',
            sha1(\App\Config\AppConfig::APP_VERSION . '|' . implode(',', $leftover)),
            function () use ($leftover, $cdStillReads, $deletable): void {
                $message = 'Detected deprecated connection/OIDC env keys (no longer read since v2.10.0): ' . implode(', ', $leftover)
                    . '. When upgrading from an older version, run cli/migrate-platform-connections.php and cli/migrate-oidc.php; '
                    . 'after confirming the values were migrated in the admin System Configuration > Platform Management page, you can remove these keys from the config file'
                    . ($deletable === []
                        ? ' (all remaining keys are CD counterparts, listed below, and must not be removed).'
                        : ' (see chapter 10 of the user configuration guide for the order and full list).');
                if ($cdStillReads !== []) {
                    $message .= ' Of these, ' . implode(', ', $cdStillReads)
                        . ' are still read by the CD container in a joint deployment (CD has no other source), '
                        . 'so do not remove them from the shared .env even if Glue already has the same values; otherwise CD will not start.';
                }
                $message .= ' Note: OIDC_RSA_PRIVATE_KEY / OIDC_KEY_FILE are not in this list; the app still reads them, so do not remove or replace them with placeholders.'
                    . ' This notice is deduplicated by key set and version change (see ci_app_settings.' . Database::BOOT_WARN_KEY_PREFIX
                    . 'deprecated_env_keys) and will not repeat on every request.';

                \App\Helper\Log::warning($message, [
                    'deprecated_env_keys' => $leftover,
                    'cd_still_reads'      => $cdStillReads,
                ]);
            }
        );
    }

    private function warnOidcSigningKeyIssues(): void
    {
        $pem = trim(\App\Support\EnvFileLoader::envVal('OIDC_RSA_PRIVATE_KEY', ''));
        if ($pem !== '' && !str_contains($pem, 'BEGIN')) {
            Database::warnOnceOnStateChange(
                'oidc_private_key_not_pem',
                sha1(\App\Config\AppConfig::APP_VERSION . '|' . $pem),
                function (): void {
                    \App\Helper\Log::error(
                        'OIDC_RSA_PRIVATE_KEY is not a PEM private key (missing the -----BEGIN ... PRIVATE KEY----- header): '
                        . 'id_token issuance and JWKS will both fail (/oauth/token returns 500). '
                        . 'Leave it empty to generate and persist the key in OIDC_KEY_FILE automatically, '
                        . 'or provide a complete RSA PEM. This warning is deduplicated by value (see ci_app_settings.'
                        . Database::BOOT_WARN_KEY_PREFIX . 'oidc_private_key_not_pem) and is not repeated on every request.'
                    );
                }
            );
        }

        $file = trim(\App\Support\EnvFileLoader::envVal('OIDC_KEY_FILE', ''));
        if ($file !== '' && is_file($file) && !is_readable($file)) {
            Database::warnOnceOnStateChange(
                'oidc_key_file_unreadable',
                sha1($file),
                function () use ($file): void {
                    \App\Helper\Log::error(
                        "OIDC private key file is currently unreadable: {$file}. If the PHP runtime user cannot read it, "
                        . 'the key cannot be reused, and downstream JWKS lookups by kid will fail signature verification '
                        . "(symptoms resemble a wrong password). Fix it with chown www-data:www-data {$file} "
                        . 'and ensure the parent directory is traversable.'
                    );
                }
            );
        }
    }

    private function assertDataEncKeyPresent(\PDO $pdo): void
    {
        if (\App\Support\EnvFileLoader::envVal(\App\Service\Encryptor::ENV_KEY, '') !== '') {
            return;
        }
        $checks = [
            \App\Config\AppConfig::TABLE_PLATFORM_CONNECTIONS => ['token', 'username', 'password'],
            \App\Config\AppConfig::TABLE_OAUTH_CLIENTS         => ['secret'],
        ];
        foreach ($checks as $table => $cols) {
            $like = implode(' OR ', array_map(fn($c) => "{$c} LIKE 'enc:v1:%'", $cols));
            try {
                $count = $pdo->query("SELECT COUNT(*) FROM {$table} WHERE {$like}")->fetchColumn();
            } catch (\Throwable $e) {
                continue;
            }
            if ((int) $count > 0) {
                throw new \RuntimeException(
                    'Detected encrypted fields but DATA_ENC_KEY is not configured; cannot decrypt platform credentials (fail-closed). '
                    . 'Configure a 32-byte base64 key in config/app.env (or root .env / k8s Secret) and restart'
                    . ' (generate with: php -r "echo base64_encode(random_bytes(32));")'
                );
            }
        }
    }

    private function logSchemaListDriftIfAny(\PDO $pdo): void
    {
        if ($this->schemaListDriftLogged) {
            return;
        }
        $drift = Database::schemaListDrift();
        if ($drift['ok']) {
            return;
        }
        $this->schemaListDriftLogged = true;
        Database::warnOnceOnStateChange(
            'schema_list_drift',
            sha1(
                \App\Config\AppConfig::APP_VERSION . '|' . implode(',', $drift['missing'])
                . '|' . implode(',', $drift['probe_unknown'])
            ),
            function () use ($drift): void {
                \App\Helper\Log::error('schema probe list does not match AppConfig table constants (admin table list may be incomplete)', [
                    'missing_from_probe' => $drift['missing'],
                    'probe_unknown'      => $drift['probe_unknown'],
                    'hint'               => 'Add the tables missing from AppConfig in Database::schemaTables() (update this whenever a new application table is added);'
                        . 'CI guards this invariant via DatabaseBootstrapTest::testSchemaProbeListCoversEveryAppOwnedTable',
                ]);
            },
            $pdo
        );
    }
}
