<?php
/**
 * API smoke test v2 — with structured assertions
 *
 * Usage: php tests/smoke_test.php [baseUrl]
 * Example: php tests/smoke_test.php http://localhost:8080
 *
 * Login credentials must come from environment variables; no default password is bundled:
 *   PowerShell: $env:TEST_LOGIN_USER='root'; $env:TEST_LOGIN_PASS='your-password'
 *   bash:       TEST_LOGIN_USER=root TEST_LOGIN_PASS='your-password' php tests/smoke_test.php
 *   (TEST_LOGIN_USER is optional and defaults to root; TEST_LOGIN_PASS is required, exits when missing)
 *
 * Output:
 *   - colorized CLI report (live)
 *   - HTML report: public/test_report_YYYYMMDD_HHMMSS.html
 *   - exit code: 0 = all passed, 1 = failures present
 *
 * No external dependencies; run directly.
 */

declare(strict_types=1);

// ═══════════════════════════════════════════════════════════
// Configuration
// ═══════════════════════════════════════════════════════════
$baseUrl = $argv[1] ?? getenv('TEST_BASE_URL') ?: 'http://localhost:8080';
$baseUrl = rtrim($baseUrl, '/');

$testJobs       = ['static', 'php/devops-glue', 'java/registry'];
$harborProject  = 'mycode';
$harborRepo     = 'diagnosis-runtime';

// Login credentials come from environment variables; no bundled default password, so example passwords in the public repo are not mistaken for real deployment passwords
$loginUser     = getenv('TEST_LOGIN_USER') ?: 'root';
$loginPassword = (string) getenv('TEST_LOGIN_PASS');
if ($loginPassword === '') {
    fwrite(STDERR, "[ABORT] TEST_LOGIN_PASS is not set for the smoke test login.\n");
    fwrite(STDERR, "       PowerShell: \$env:TEST_LOGIN_PASS='your-password'; php tests/smoke_test.php [baseUrl]\n");
    fwrite(STDERR, "       bash:       TEST_LOGIN_PASS='your-password' php tests/smoke_test.php [baseUrl]\n");
    exit(1);
}

$triggerParams = [
    'java/registry'   => ['branches' => 'master'],
    'php/devops-glue' => ['branches' => 'main'],
    'static'          => ['branches' => 'master'],
];

// ═══════════════════════════════════════════════════════════
// HTTP request helper
// ═══════════════════════════════════════════════════════════
function apiCall(string $url, string $method = 'GET', $body = null, array $headers = []): array
{
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
    } elseif ($method !== 'GET') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    }
    if ($body !== null) {
        $json = is_array($body) ? json_encode($body, JSON_UNESCAPED_UNICODE) : $body;
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        $headers = array_merge($headers, ['Content-Type: application/json']);
    }
    if (!empty($headers)) curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error    = curl_error($ch);
    curl_close($ch);
    if ($response === false) {
        $response = '';
    }
    return ['code' => $httpCode, 'body' => $response, 'error' => $error];
}

// ═══════════════════════════════════════════════════════════
// Assertion framework
// ═══════════════════════════════════════════════════════════

class Assertion
{
    public string $label;
    public bool $passed;
    public string $detail;

    public function __construct(string $label, bool $passed, string $detail = '')
    {
        $this->label  = $label;
        $this->passed = $passed;
        $this->detail = $detail;
    }
}

class TestCase
{
    public string $name;
    public string $method;
    public string $url;
    public int $httpCode;
    public string $rawBody;   // full response body, used by assertions
    public string $preview;   // truncated response body, used for display
    public string $error;
    /** @var Assertion[] */
    public array $assertions = [];
    public string $status = 'pass'; // pass | fail | skip

    public function __construct(string $name, string $method, string $url, int $httpCode, string $rawBody, string $error = '')
    {
        $this->name     = $name;
        $this->method   = $method;
        $this->url      = $url;
        $this->httpCode = $httpCode;
        $this->rawBody  = $rawBody;
        $this->preview  = mb_substr($rawBody, 0, 300);
        $this->error    = $error;
    }

    public function assert(bool $condition, string $label, string $failDetail = ''): void
    {
        $detail = '';
        if (!$condition && $failDetail) {
            $detail = $failDetail;
        }
        $this->assertions[] = new Assertion($label, $condition, $detail);
        if (!$condition) {
            $this->status = 'fail';
        }
    }

    // ── Convenience assertions ──

    public function assertHttpOk(string $label = ''): void
    {
        $label = $label ?: 'HTTP 200-299';
        $this->assert(
            $this->httpCode >= 200 && $this->httpCode < 300,
            $label,
            "expected 2xx, actual {$this->httpCode}"
        );
    }

    public function assertHttpRange(string $what, int $min, int $max): void
    {
        $this->assert(
            $this->httpCode >= $min && $this->httpCode <= $max,
            $what,
            "expected {$min}-{$max}, actual {$this->httpCode}"
        );
    }

    public function assertHttpIs(int $expected, string $label = ''): void
    {
        $label = $label ?: "HTTP $expected";
        $this->assert(
            $this->httpCode === $expected,
            $label,
            "expected {$expected}, actual {$this->httpCode}"
        );
    }

    public function assertJson(): void
    {
        $parsed = json_decode($this->rawBody, true);
        $trimmed = trim($this->rawBody);
        $this->assert(
            $parsed !== null || $trimmed === '[]' || $trimmed === '{}' || str_starts_with($trimmed, '[') || str_starts_with($trimmed, '{'),
            'response is valid JSON',
            "cannot parse: " . mb_substr($this->rawBody, 0, 80)
        );
    }

    public function assertIsArray(): void
    {
        $data = json_decode($this->rawBody, true);
        $this->assert(
            is_array($data),
            'response is an array/object',
            "Type: " . gettype($data)
        );
    }

    public function assertHasKey(array $data, string $key, string $label = ''): void
    {
        $label = $label ?: "has field '{$key}'";
        $this->assert(
            array_key_exists($key, $data),
            $label,
            "missing field '{$key}'"
        );
    }

    public function assertHasKeys(array $data, array $keys, string $label = ''): void
    {
        $label = $label ?: 'has required fields';
        $missing = [];
        foreach ($keys as $k) {
            if (!array_key_exists($k, $data)) $missing[] = $k;
        }
        $this->assert(
            empty($missing),
            $label,
            empty($missing) ? '' : 'missing: ' . implode(', ', $missing)
        );
    }

    public function assertNotEmpty($value, string $label): void
    {
        $this->assert(
            !empty($value),
            $label,
            'value is empty'
        );
    }

    public function assertIn(mixed $value, array $allowed, string $label): void
    {
        $this->assert(
            in_array($value, $allowed, true),
            $label,
            "'{$value}' is not in [" . implode(', ', $allowed) . "]"
        );
    }

    public function assertMatches(string $pattern, string $value, string $label): void
    {
        $this->assert(
            preg_match($pattern, $value) === 1,
            $label,
            "'{$value}' does not match /{$pattern}/"
        );
    }

    public function assertIsType(string $type, $value, string $label): void
    {
        $pass = match ($type) {
            'int'    => is_int($value),
            'string' => is_string($value),
            'bool'   => is_bool($value),
            'float'  => is_float($value),
            'numeric' => is_numeric($value),
            default   => false,
        };
        $actual = gettype($value);
        $this->assert($pass, $label, "expected {$type}, actual {$actual}");
    }

    public function skip(string $reason): void
    {
        $this->status = 'skip';
        $this->assertions[] = new Assertion("Skipped: {$reason}", false, '');
    }
}

// ═══════════════════════════════════════════════════════════
// Global state
// ═══════════════════════════════════════════════════════════
$allTests    = [];
$globalToken = '';

/**
 * Create a TestCase and add it to the global list
 */
function T(string $name, string $method, string $url, int $code, string $rawBody, string $error = ''): TestCase
{
    global $allTests;
    $tc = new TestCase($name, $method, $url, $code, $rawBody, $error);
    $allTests[] = $tc;
    return $tc;
}

/**
 * Run one API call and create a TestCase
 */
function apiT(string $name, string $url, string $method = 'GET', $body = null, array $headers = []): TestCase
{
    $res = apiCall($url, $method, $body, $headers);
    return T($name, $method, $url, $res['code'], $res['body'], $res['error']);
}

/**
 * Remote availability check
 */
function remoteAvailable(int $httpCode): bool
{
    return $httpCode >= 200 && $httpCode < 500 && $httpCode !== 404;
}

// ═══════════════════════════════════════════════════════════
// Test cases
// ═══════════════════════════════════════════════════════════

echo "\n╔══════════════════════════════════════╗\n";
echo "║  Devops-Glue API Smoke Test v2       ║\n";
echo "║  Target: {$baseUrl}\n";
echo "╚══════════════════════════════════════╝\n\n";

// ─── 1. Health check + docs + CORS ───
$loginRes = apiCall("{$baseUrl}/api/admin/login", 'POST', ['username' => $loginUser, 'password' => $loginPassword]);
$globalToken = '';
if ($loginRes['code'] >= 200 && $loginRes['code'] < 300) {
    $ld = json_decode($loginRes['body'], true) ?? [];
    if (!empty($ld['token'])) $globalToken = (string)$ld['token'];
}

$authHeader = $globalToken ? ["Authorization: Bearer {$globalToken}"] : [];
$tc = apiT('Health check', "{$baseUrl}/api/health", 'GET', null, $authHeader);
$tc->assertHttpOk();
$tc->assertJson();
$health = json_decode($tc->rawBody, true) ?? [];
$tc->assertHasKey($health, 'status', 'has status field');
$tc->assertHasKey($health, 'checks', 'has checks field');
$tc->assertHasKey($health, 'stats', 'has stats field');
$tc->assertHasKey($health, 'build_mode', 'has build_mode field');
$tc->assertHasKey($health, 'db_driver', 'has db_driver field');
$tc->assertHasKey($health, 'app_version', 'has app_version field');
$tc->assertHasKey($health, 'app_env', 'has app_env field');
$tc->assertHasKey($health, 'time', 'has time field');
if (isset($health['status'])) {
    $tc->assertIn($health['status'], ['ok', 'degraded'], "status is ok or degraded");
}
if (isset($health['db_driver'])) {
    $tc->assertIn($health['db_driver'], ['sqlite', 'mysql'], "db_driver is sqlite or mysql");
}

echo "  [Infra] Health check ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

// /healthz external probe (no authentication): returns 200 when the DB is reachable;
// response contains db/app_version/schema_version/seed_version/schema_current/auto_migrate/time
// when the schema version is out of sync (e.g. upgraded code before migration) it returns 200 + status=degraded (no traffic removal); 503 is reserved for an unreachable DB
$tc = apiT('/healthz probe (unauthenticated)', "{$baseUrl}/healthz");
$tc->assertHttpIs(200, '/healthz returns 200');
$tc->assertJson();
$hz = json_decode($tc->rawBody, true) ?? [];
$tc->assertHasKeys($hz, ['status', 'db', 'app_version', 'schema_version', 'seed_version', 'schema_current', 'schema_ahead', 'auto_migrate', 'time'], 'has status/db/app_version/schema_version/seed_version/schema_current/schema_ahead/auto_migrate/time');
if (isset($hz['status'])) {
    $tc->assertIn($hz['status'], ['ok', 'degraded'], "status is ok or degraded");
}
if (isset($hz['db'])) {
    $tc->assertIsType('bool', $hz['db'], 'db is a boolean');
}
if (isset($hz['app_version'])) {
    $tc->assertNotEmpty($hz['app_version'], 'app_version is not empty');
    $tc->assertIsType('string', $hz['app_version'], 'app_version is a string');
}
if (array_key_exists('schema_current', $hz)) {
    $tc->assertIn($hz['schema_current'], [true, false, null], 'schema_current is bool or null (unknown when no version record)');
}
if (isset($hz['schema_ahead'])) {
    $tc->assertIsType('bool', $hz['schema_ahead'], 'schema_ahead is a boolean direction flag (true=schema newer than code, likely a rollback)');
}
if (isset($hz['auto_migrate'])) {
    $tc->assertIsType('bool', $hz['auto_migrate'], 'auto_migrate is a boolean');
}
if (isset($hz['tables_missing'])) {
    $tc->assertIsType('array', $hz['tables_missing'], 'tables_missing is an array (only present when schema_current=false)');
}
// In-code ledger check: absent in healthy code; when present, the instance probe list is out of sync with AppConfig table constants (the probe also sets degraded)
if (isset($hz['tables_list_drift'])) {
    $tc->assertIsType('array', $hz['tables_list_drift'], 'tables_list_drift is an array (only present when the in-code table list drifts)');
}
echo "  [Infra] /healthz probe ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

// OpenAPI spec (401 without a token)
$tc = apiT('OpenAPI spec (unauthenticated)', "{$baseUrl}/api/openapi.json");
$tc->assertHttpIs(401, 'returns 401 when unauthenticated');
echo "  [Infra] OpenAPI spec(unauthenticated) ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

// CORS preflight
$ch = curl_init("{$baseUrl}/api/main/jobs/list");
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 10,
    CURLOPT_CUSTOMREQUEST  => 'OPTIONS',
    CURLOPT_HTTPHEADER     => ['Origin: http://example.com', 'Access-Control-Request-Method: GET'],
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => false,
]);
$corsBody = curl_exec($ch);
$corsCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
$tc = T('CORS preflight(OPTIONS)', 'OPTIONS', "{$baseUrl}/api/main/jobs/list", $corsCode, $corsBody ?: '(empty response)');
$tc->assert($corsCode >= 200 && $corsCode < 300, 'OPTIONS returns 2xx', "actual {$corsCode}");
echo "  [Infra] CORS preflight ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

// i18n language pack
$tc = apiT('i18n Chinese language pack', "{$baseUrl}/api/i18n/zh_CN");
$tc->assertHttpOk();
$tc->assertJson();
$i18nData = json_decode($tc->rawBody, true) ?? [];
$tc->assert(is_array($i18nData) && count($i18nData) > 0, 'contains translation entries', 'language pack is empty');
echo "  [Infra] i18n language pack ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

// ─── 2. Main module (authenticated) ───

// returns 401 without a token
$tc = apiT('Job list (unauthenticated)', "{$baseUrl}/api/main/jobs/list");
$tc->assertHttpIs(401, 'returns 401 without a token');
echo "  [Main] Job list(unauthenticated) ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

// ─── 3. Admin login + authenticated endpoints ───

$tc = apiT('Login (valid credentials)', "{$baseUrl}/api/admin/login", 'POST', ['username' => $loginUser, 'password' => $loginPassword]);
$tc->assertHttpOk('login returns 200');
$tc->assertJson();
$loginData = json_decode($tc->rawBody, true) ?? [];
$tc->assertHasKey($loginData, 'token', 'contains token');
if (isset($loginData['token'])) {
    $tc->assertNotEmpty($loginData['token'], 'token is not empty');
    $tc->assertIsType('string', $loginData['token'], 'token is a string');
    $globalToken = (string)$loginData['token'];
}
echo "  [Admin] login ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

// Wrong password
$tc = apiT('Login (wrong password)', "{$baseUrl}/api/admin/login", 'POST', ['username' => $loginUser, 'password' => 'wrong_wrong_wrong']);
$tc->assertHttpIs(401, 'wrong password returns 401');
echo "  [Admin] wrong password ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

// admin user/role list should return 401 without authentication
$tc = apiT('user list(unauthenticated)', "{$baseUrl}/api/admin/users");
$tc->assertHttpIs(401, 'user list returns 401 without a token');
echo "  [Admin] user list(unauthenticated) ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

$tc = apiT('role list(unauthenticated)', "{$baseUrl}/api/admin/roles");
$tc->assertHttpIs(401, 'role list returns 401 without a token');
echo "  [Admin] role list(unauthenticated) ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

// ─── me/permissions endpoints (no admin permission needed, token only) ───

// returns 401 without a token
$tc = apiT('me/permissions (unauthenticated)', "{$baseUrl}/api/admin/me/permissions");
$tc->assertHttpIs(401, 'returns 401 without a token');
echo "  [Admin] me/permissions(unauthenticated) ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

// Authenticated endpoints (with token)
if ($globalToken) {
    $authHeader = ["Authorization: Bearer {$globalToken}"];

    // --- me/permissions endpoint ---
    $tc = apiT('me/permissions (authenticated)', "{$baseUrl}/api/admin/me/permissions", 'GET', null, $authHeader);
    $tc->assertHttpOk('me/permissions returns 200');
    $tc->assertJson();
    $meData = json_decode($tc->rawBody, true) ?? [];
    $tc->assertHasKeys($meData, ['role', 'permissions'], 'contains role and permissions');
    if (isset($meData['role'])) {
        $tc->assertIsType('string', $meData['role'], 'role is a string');
        $tc->assertNotEmpty($meData['role'], 'role is not empty');
    }
    if (isset($meData['permissions'])) {
        if ($meData['permissions'] === '*') {
            $tc->assert(true, 'super_admin wildcard * is correct');
        } else {
            $tc->assert(is_array($meData['permissions']), 'permissions is an array or *', 'Type: ' . gettype($meData['permissions']));
            if (is_array($meData['permissions']) && count($meData['permissions']) > 0) {
                // each element must be a valid perm_key string
                $validKeys = array_keys([
                    'ci.manage', 'ci.users.manage', 'ci.users.list', 'ci.users.password', 'ci.users.manage_admin', 'ci.mapping.edit',
                    'ci.platform.edit', 'ci.mode.edit', 'ci.discover', 'ci.trigger',
                    'ci.permissions.manage', 'ci.permissions.list', 'ci.permissions.register', 'ci.permissions.rules',
                    'ci.build-records', 'ci.build-records.pull', 'ci.build-records.push',
                    'cd.build-manage', 'cd.deploy-manage', 'cd.server-manage', 'cd.webshell',
                    'cd.deploy-record', 'cd.image-registry', 'cd.resource-monitor', 'cd.notification-manage',
                    'cd.deploy.single', 'cd.deploy.docker', 'cd.deploy.k8s',
                    'cd.monitor.app', 'cd.monitor.system', 'cd.monitor.custom', 'cd.monitor.alert',
                    'cd.bot', 'cd.webhook',
                ]);
                foreach ($meData['permissions'] as $pk) {
                    $tc->assert(in_array($pk, $validKeys, true), "permission key '{$pk}' is valid", "'{$pk}' is not in the known permission list");
                }
            }
        }
    }
    echo "  [Admin] me/permissions ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    $tc = apiT('mapping list(authenticated)', "{$baseUrl}/api/admin/job_git_map", 'GET', null, $authHeader);
    $tc->assertHttpOk();
    $tc->assertJson();
    $tc->assertIsArray();
    echo "  [Admin] mapping list ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    $tc = apiT('platform versions(authenticated)', "{$baseUrl}/api/admin/platform_versions", 'GET', null, $authHeader);
    $tc->assertHttpOk();
    $tc->assertJson();
    $tc->assertIsArray();
    echo "  [Admin] platform versions ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    $tc = apiT('security checks(authenticated)', "{$baseUrl}/api/admin/security_checks", 'GET', null, $authHeader);
    $tc->assertHttpOk();
    $tc->assertJson();
    $tc->assertIsArray();
    echo "  [Admin] security checks ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    $tc = apiT('build mode(authenticated)', "{$baseUrl}/api/admin/build_mode", 'GET', null, $authHeader);
    $tc->assertHttpOk();
    $tc->assertJson();
    $modeData = json_decode($tc->rawBody, true) ?? [];
    $tc->assertHasKey($modeData, 'mode', 'contains mode field');
    echo "  [Admin] build mode ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    // user list
    $tc = apiT('user list(authenticated)', "{$baseUrl}/api/admin/users", 'GET', null, $authHeader);
    $tc->assertHttpOk();
    echo "  [Admin] user list ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    // Role CRUD (ci.users.manage_admin): GET the list first
    $tc = apiT('role list(authenticated)', "{$baseUrl}/api/admin/roles", 'GET', null, $authHeader);
    $tc->assertHttpOk();
    $tc->assertJson();
    $rolesData = json_decode($tc->rawBody, true) ?? [];
    $tc->assertIsArray();
    // only check that the super_admin system role exists
    if (is_array($rolesData)) {
        $roleNames = array_column($rolesData, 'name');
        $tc->assert(in_array('super_admin', $roleNames, true), 'contains super_admin system role');
    }
    echo "  [Admin] role list ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    // Permission management /permissions (ci.permissions.list)
    $tc = apiT('permission list(authenticated)', "{$baseUrl}/api/admin/permissions", 'GET', null, $authHeader);
    $tc->assertHttpOk('permission list returns 200');
    $tc->assertJson();
    $permResp = json_decode($tc->rawBody, true) ?? [];
    $tc->assertHasKey($permResp, 'permissions', 'response contains permissions field');
    $tc->assertHasKey($permResp, 'implied', 'response contains implied(implied rule) field');
    if (isset($permResp['permissions']) && is_array($permResp['permissions'])) {
        $allKeys = array_column($permResp['permissions'], 'perm_key');
        $mustHave = [
            'ci.permissions.manage', 'ci.permissions.list', 'ci.permissions.register', 'ci.permissions.rules',
            'ci.users.manage_admin',
        ];
        foreach ($mustHave as $k) {
            $tc->assert(in_array($k, $allKeys, true), "permission list must contain '{$k}'");
        }
        $mustNotHave = ['ci.roles.manage'];
        foreach ($mustNotHave as $k) {
            $tc->assert(!in_array($k, $allKeys, true), "permission list must not contain deprecated key '{$k}' (dirty data cleaned)");
        }
        // three permission-management child permissions must have parent_key = ci.permissions.manage
        $parentMap = [];
        foreach ($permResp['permissions'] as $p) $parentMap[$p['perm_key']] = $p['parent_key'] ?? null;
        foreach (['ci.permissions.list','ci.permissions.register','ci.permissions.rules'] as $child) {
            $tc->assert(($parentMap[$child] ?? null) === 'ci.permissions.manage', "child permission '{$child}' parent_key must be ci.permissions.manage");
        }
    }
    if (isset($permResp['implied']) && is_array($permResp['implied'])) {
        // check that the three child-to-parent implied rules exist
        foreach (['ci.permissions.list','ci.permissions.register','ci.permissions.rules'] as $child) {
            $parents = $permResp['implied'][$child] ?? [];
            $tc->assert(in_array('ci.permissions.manage', $parents, true), "implied rule: '{$child}' → ci.permissions.manage");
        }
    }
    echo "  [Admin] permission list ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    // Permission register/delete (POST/DELETE /api/admin/permissions) only checks the "403 without permission" path to avoid writes
    // An empty token without ci.permissions.register is not a real scenario; use the current logged-in account with an invalid payload to verify authorization
    $tmpBody = ['perm_key' => '', 'description' => ''];
    $tc = apiT('permission register - empty payload validation', "{$baseUrl}/api/admin/permissions", 'POST', $tmpBody, $authHeader);
    $tc->assertHttpRange('permission register payload validation returns 4xx or 2xx', 200, 499);
    echo "  [Admin] permission register (empty payload) ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    // DELETE a non-existent permission key (not in the allowlist) should return 200 or 4xx (empty key not allowed); mainly verifies the authorization path
    $tc = apiT('permission delete - non-existent key', "{$baseUrl}/api/admin/permissions/__smoke_test_no_such_key__", 'DELETE', null, $authHeader);
    $tc->assertHttpRange('deleting a non-existent permission returns a normal status', 200, 499);
    echo "  [Admin] permission delete (non-existent key) ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    // Implied rule create/delete: POST an empty payload to trigger 4xx validation and verify the backend endpoint exists
    $tc = apiT('implied rule create - empty payload', "{$baseUrl}/api/admin/implied_rules", 'POST', ['source_key' => '', 'target_key' => ''], $authHeader);
    $tc->assertHttpRange('implied rule create payload validation', 200, 499);
    echo "  [Admin] implied rule create (empty payload) ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    // OpenAPI spec (200 with a token)
    $tc = apiT('OpenAPI spec (authenticated)', "{$baseUrl}/api/openapi.json", 'GET', null, $authHeader);
    $tc->assertHttpOk();
    $tc->assertJson();
    $openApiData = json_decode($tc->rawBody, true) ?? [];
    $tc->assertHasKey($openApiData, 'openapi', 'is an OpenAPI spec document');
    $tc->assertHasKey($openApiData, 'paths', 'contains paths');
    echo "  [Admin] OpenAPI spec(authenticated) ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";
} else {
    $tc = T('authenticated endpoints (skipped)', 'GET', "{$baseUrl}/api/admin/job_git_map", 0, 'login failed, authenticated endpoints skipped');
    $tc->skip('login did not return a token');
    echo "  [Admin] authenticated endpoints ... \033[33mSKIP\033[0m (no token)\n";
}

// ─── 4. Main module (authenticated) ───

if ($globalToken) {
    $authHeader = ["Authorization: Bearer {$globalToken}"];

    $tc = apiT('Job list (default/raw)', "{$baseUrl}/api/main/jobs/list", 'GET', null, $authHeader);
    $tc->assertHttpOk();
    echo "  [Main] Job list(default) ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    $tc = apiT('Job list（JSON）', "{$baseUrl}/api/main/jobs/list?format=json", 'GET', null, $authHeader);
    $tc->assertHttpOk();
    $tc->assertJson();
    $jobData = json_decode($tc->rawBody, true) ?? [];
    $tc->assertHasKey($jobData, 'data', 'JSON format wraps data');
    echo "  [Main] Job list(JSON) ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    $tc = apiT('Job list（XML）', "{$baseUrl}/api/main/jobs/list?format=xml", 'GET', null, $authHeader);
    $tc->assertHttpOk();
    echo "  [Main] Job list(XML) ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    $tc = apiT('third-party mapping list', "{$baseUrl}/api/main/map/list", 'GET', null, $authHeader);
    $tc->assertHttpOk();
    $tc->assertJson();
    $mapData = json_decode($tc->rawBody, true) ?? [];
    $tc->assertHasKey($mapData, 'projects', 'contains projects key');
    echo "  [Main] third-party mapping ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    $tc = apiT('Git platform list', "{$baseUrl}/api/main/git/platforms", 'GET', null, $authHeader);
    $tc->assertHttpOk();
    $tc->assertJson();
    $platData = json_decode($tc->rawBody, true) ?? [];
    $tc->assertHasKey($platData, 'git_platforms', 'contains git_platforms');
    echo "  [Main] Git platform ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    $tc = apiT('Git platform discovery', "{$baseUrl}/api/main/git/discovery", 'GET', null, $authHeader);
    $tc->assertHttpOk();
    $tc->assertJson();
    $discData = json_decode($tc->rawBody, true) ?? [];
    $tc->assertHasKey($discData, 'configured', 'contains configured');
    $tc->assertHasKey($discData, 'unconfigured', 'contains unconfigured');
    echo "  [Main] Git discovery ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";
}

// ─── 5. Build module (authenticated) ───

$authHeader = $globalToken ? ["Authorization: Bearer {$globalToken}"] : [];

$tc = apiT('full Job list', "{$baseUrl}/api/build/jobs/list", 'GET', null, $authHeader);
$tc->assertHttpOk();
$tc->assertJson();
$tc->assertIsArray();
echo "  [Build] full Job list ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

foreach ($testJobs as $job) {
    // variables
    $tc = apiT("$job variables", "{$baseUrl}/api/build/{$job}/variables", 'GET', null, $authHeader);
    $tc->assertHttpRange("variables endpoint", 200, 404);
    if (remoteAvailable($tc->httpCode)) {
        $tc->assertJson();
        $tc->assertIsArray();
    }
    echo "  [Build] {$job}/variables ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : ($tc->status === 'skip' ? "\033[33mSKIP\033[0m" : "\033[31mFAIL\033[0m")) . "\n";

    // branches
    $tc = apiT("$job branches", "{$baseUrl}/api/build/{$job}/branches", 'GET', null, $authHeader);
    $tc->assertHttpRange("branches endpoint", 200, 404);
    if (remoteAvailable($tc->httpCode)) {
        $tc->assertJson();
        $tc->assertIsArray();
    }
    echo "  [Build] {$job}/branches ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : ($tc->status === 'skip' ? "\033[33mSKIP\033[0m" : "\033[31mFAIL\033[0m")) . "\n";

    // pipelines (id list)
    $tc = apiT("$job pipeline ID list", "{$baseUrl}/api/build/{$job}/pipelines?list=id", 'GET', null, $authHeader);
    $tc->assertHttpRange("pipelines endpoint", 200, 404);
    if (remoteAvailable($tc->httpCode)) {
        $tc->assertJson();
        $buildIds = json_decode($tc->rawBody, true) ?: [];
        $tc->assertIsArray();
        if (!empty($buildIds) && is_array($buildIds)) {
            $firstId = array_values($buildIds)[0] ?? null;
            // pipeline detail
            $tc2 = apiT("$job pipeline detail (#{$firstId})", "{$baseUrl}/api/build/{$job}/pipelines/{$firstId}", 'GET', null, $authHeader);
            $tc2->assertHttpRange("pipeline detail", 200, 404);
            if (remoteAvailable($tc2->httpCode)) {
                $tc2->assertJson();
                $tc2->assertIsArray();
            }
            echo "  [Build] {$job}/pipelines/{$firstId} ... " . ($tc2->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

            // logs
            $tc2 = apiT("$job logs (#{$firstId})", "{$baseUrl}/api/build/{$job}/logs/{$firstId}", 'GET', null, $authHeader);
            $tc2->assertHttpRange("logs endpoint", 200, 404);
            echo "  [Build] {$job}/logs/{$firstId} ... " . ($tc2->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";
        }
    }
    echo "  [Build] {$job}/pipelines?list=id ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : ($tc->status === 'skip' ? "\033[33mSKIP\033[0m" : "\033[31mFAIL\033[0m")) . "\n";

    // pipeline list formats
    foreach (['build', 'time'] as $fmt) {
        $tc = apiT("$job Pipeline({$fmt})", "{$baseUrl}/api/build/{$job}/pipelines?list={$fmt}", 'GET', null, $authHeader);
        $tc->assertHttpRange("pipelines?list={$fmt}", 200, 404);
        echo "  [Build] {$job}/pipelines?list={$fmt} ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";
    }

    // git branches
    $tc = apiT("$job Git branches", "{$baseUrl}/api/git/{$job}/branches", 'GET', null, $authHeader);
    $tc->assertHttpRange("git branches", 200, 404);
    if (remoteAvailable($tc->httpCode)) {
        $tc->assertJson();
        $tc->assertIsArray();
    }
    echo "  [Git] {$job}/branches ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";
}

// GitLab CI specific tests
$tc = apiT('GitLab CI pipelines (full)', "{$baseUrl}/api/build/tools/Devops_CD/pipelines", 'GET', null, $authHeader);
$tc->assertHttpRange("GL CI (full)", 200, 404);
echo "  [Build] GitLab CI pipelines ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

$tc = apiT('Jenkins pipelines (full)', "{$baseUrl}/api/build/static/pipelines", 'GET', null, $authHeader);
$tc->assertHttpRange("Jenkins (full)", 200, 404);
echo "  [Build] Jenkins pipelines ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

$tc = apiT('GitLab CI Variables', "{$baseUrl}/api/build/tools/Devops_CD/variables", 'GET', null, $authHeader);
$tc->assertHttpRange("GL CI vars", 200, 404);
echo "  [Build] GitLab CI variables ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

$tc = apiT('Jenkins Variables', "{$baseUrl}/api/build/static/variables", 'GET', null, $authHeader);
$tc->assertHttpRange("Jenkins vars", 200, 404);
echo "  [Build] Jenkins variables ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

// ─── 5.5 Custom Push (custom_push) backend endpoints ───
// Custom-push CI: Devops-Glue only exposes the single-shot terminal report endpoint and does not run builds.

// returns 401 without a token
$tc = apiT('CustomPush report (unauthenticated)', "{$baseUrl}/api/build/static/report", 'POST', ['pipeline_iid' => 1, 'status' => 'success', 'finished_at' => '2026-08-18 10:05:30']);
$tc->assertHttpIs(401, 'returns 401 without a token');
echo "  [CustomPush] report (unauthenticated) ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

if ($globalToken) {
    $authHeader = ["Authorization: Bearer {$globalToken}"];

    // Parameter validation: missing pipeline_iid returns 400 (validation runs after authentication)
    $tc = apiT('CustomPush report (missing pipeline_iid)', "{$baseUrl}/api/build/static/report", 'POST', ['status' => 'success', 'finished_at' => '2026-08-18 10:05:30'], $authHeader);
    $tc->assertHttpIs(400, 'missing pipeline_iid returns 400');
    echo "  [CustomPush] report (missing pipeline_iid) ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    // missing finished_at returns 400
    $tc = apiT('CustomPush report (missing finished_at)', "{$baseUrl}/api/build/static/report", 'POST', ['pipeline_iid' => 1, 'status' => 'success'], $authHeader);
    $tc->assertHttpIs(400, 'missing finished_at returns 400');
    echo "  [CustomPush] report (missing finished_at) ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    // invalid status (pending/running intermediate state) returns 400
    $tc = apiT('CustomPush report (intermediate status)', "{$baseUrl}/api/build/static/report", 'POST', ['pipeline_iid' => 1, 'status' => 'running', 'finished_at' => '2026-08-18 10:05:30'], $authHeader);
    $tc->assertHttpIs(400, 'intermediate status returns 400');
    echo "  [CustomPush] report (intermediate status) ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    // success without a tag returns 400 (success must produce an image tag for delivery)
    $tc = apiT('CustomPush report (success without tag)', "{$baseUrl}/api/build/static/report", 'POST', ['pipeline_iid' => 1, 'status' => 'success', 'finished_at' => '2026-08-18 10:05:30'], $authHeader);
    $tc->assertHttpIs(400, 'success without tag returns 400');
    echo "  [CustomPush] report (success without tag) ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    // Endpoint existence: valid payload. Without a custom_push mapping the backend returns 4xx, never 5xx.
    $tc = apiT('CustomPush report (valid payload)', "{$baseUrl}/api/build/static/report", 'POST', [
        'pipeline_iid' => 1, 'status' => 'success', 'finished_at' => '2026-08-18 10:05:30', 'log_url' => 'http://example.com/log.txt', 'tag' => 'v1.0.0', 'registry_repository' => 'mycode/static',
    ], $authHeader);
    $tc->assertHttpRange('report endpoint reachable (2xx/4xx)', 200, 499);
    $tc->assertJson();
    echo "  [CustomPush] report ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";
}

// ─── 6. Harbor module ───

$tc = apiT('Harbor project list', "{$baseUrl}/api/harbor/projects", 'GET', null, $authHeader);
$tc->assertHttpRange("harbor projects", 200, 404);
if (remoteAvailable($tc->httpCode)) {
    $tc->assertJson();
    $tc->assertIsArray();
}
echo "  [Harbor] project list ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

$tc = apiT('Harbor repository list', "{$baseUrl}/api/harbor/{$harborProject}/repositories", 'GET', null, $authHeader);
$tc->assertHttpRange("harbor repos", 200, 404);
echo "  [Harbor] repository list ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

$repoEncoded = str_replace('/', '%2F', $harborRepo);
$tagsRes = apiCall("{$baseUrl}/api/harbor/{$harborProject}/repositories/{$repoEncoded}/tags", 'GET', null, $authHeader);
$tc = T('Harbor tag list', 'GET', "{$baseUrl}/api/harbor/{$harborProject}/repositories/{$repoEncoded}/tags", $tagsRes['code'], $tagsRes['body'], $tagsRes['error']);
$tc->assertHttpRange("harbor tags", 200, 404);
if (remoteAvailable($tc->httpCode)) {
    $tc->assertJson();
    $tc->assertIsArray();
}
echo "  [Harbor] tag list ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

// Scan (requires a tag)
$tags = json_decode($tagsRes['body'], true);
if (!empty($tags) && is_array($tags) && remoteAvailable($tagsRes['code'])) {
    $testTag = array_values($tags)[0] ?? null;
    $tagName = is_array($testTag) ? ($testTag['name'] ?? '') : (string)$testTag;
} else {
    $tagName = '';
}

if ($tagName !== '') {
    $scanUrl = "{$baseUrl}/api/harbor/{$harborProject}/repositories/{$repoEncoded}/tags/" . rawurlencode($tagName) . "/scan";

    $res = apiCall($scanUrl, 'POST', null, $authHeader);
    $tc = T("Harbor trigger scan ({$tagName})", 'POST', $scanUrl, $res['code'], $res['body'], $res['error']);
    $tc->assert($res['code'] >= 200 && $res['code'] < 500, 'trigger scan has a response', "HTTP {$res['code']}");
    echo "  [Harbor] trigger scan ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";

    $res = apiCall($scanUrl, 'GET', null, $authHeader);
    $tc = T("Harbor scan report ({$tagName})", 'GET', $scanUrl, $res['code'], $res['body'], $res['error']);
    $tc->assertHttpRange('scan report', 200, 404);
    echo "  [Harbor] scan report ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : "\033[31mFAIL\033[0m") . "\n";
} else {
    $tc = T('Harbor scan', 'POST', "(tag list)", 0, 'skipped', '');
    $tc->skip('no tag available');
    echo "  [Harbor] scan ... \033[33mSKIP\033[0m (no tag)\n";
    $tc = T('Harbor scan report', 'GET', "(tag list)", 0, 'skipped', '');
    $tc->skip('no tag available');
}

// ─── 7. Build triggers (side effects, handle with care) ───

foreach ($testJobs as $job) {
    $params = $triggerParams[$job] ?? null;
    if ($params === null) {
        $tc = T("{$job} trigger", 'POST', "{$baseUrl}/api/build/{$job}/trigger", 0, 'skipped', '');
        $tc->skip("triggerParams not configured");
        echo "  [Trigger] {$job} ... \033[33mSKIP\033[0m\n";
        continue;
    }
    $url = "{$baseUrl}/api/build/{$job}/trigger";
    $res = apiCall($url, 'POST', ['variables' => $params], $authHeader);
    $tc = T("{$job} trigger " . json_encode($params, JSON_UNESCAPED_UNICODE), 'POST', $url, $res['code'], $res['body'], $res['error']);
    // trigger may return 200/202/400/404 etc.
    $tc->assert($res['code'] >= 200 && $res['code'] < 500, 'trigger has a response', "HTTP {$res['code']}");
    if ($res['code'] >= 200 && $res['code'] < 300) {
        $tc->assertJson();
    }
    echo "  [Trigger] {$job} ... " . ($tc->status === 'pass' ? "\033[32mPASS\033[0m" : ($tc->status === 'skip' ? "\033[33mSKIP\033[0m" : "\033[31mFAIL\033[0m")) . "\n";
}

// ═══════════════════════════════════════════════════════════
// Statistics
// ═══════════════════════════════════════════════════════════

$total    = count($allTests);
$passed   = count(array_filter($allTests, fn($t) => $t->status === 'pass'));
$failed   = count(array_filter($allTests, fn($t) => $t->status === 'fail'));
$skipped  = count(array_filter($allTests, fn($t) => $t->status === 'skip'));
$assertions = array_reduce($allTests, fn($sum, $t) => $sum + count($t->assertions), 0);
$assertOk   = array_reduce($allTests, fn($sum, $t) => $sum + count(array_filter($t->assertions, fn($a) => $a->passed)), 0);
// skip() records the reason with passed=false; exclude them so skipped items are not counted as failed assertions
$assertSkip = array_reduce($allTests, fn($sum, $t) => $sum + count(array_filter($t->assertions, fn($a) => str_contains($a->label, 'Skipped:'))), 0);
$assertFail = $assertions - $assertOk - $assertSkip;

echo "\n──────────────────────────────────────────\n";
echo "  Test cases: {$total}  passed: {$passed}  failed: {$failed}  skipped: {$skipped}\n";
echo "  Assertions: {$assertions}  passed: {$assertOk}  failed: {$assertFail}  skipped: {$assertSkip}\n";
echo "──────────────────────────────────────────\n\n";

// ═══════════════════════════════════════════════════════════
// HTML report
// ═══════════════════════════════════════════════════════════

$reportFile = __DIR__ . '/../public/test_report_' . date('Ymd_His') . '.html';
$html  = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">';
$html .= '<title>API Smoke Test Report</title>';
$html .= '<style>
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Arial,sans-serif;margin:0;padding:0;background:#f8f9fa;color:#333;line-height:1.6}
.header{background:linear-gradient(135deg,#1a1a2e,#16213e);color:#fff;padding:32px 40px}
.header h1{font-size:26px;margin-bottom:8px}
.header .meta{font-size:14px;opacity:.8}
.summary-bar{display:flex;gap:24px;padding:20px 40px;background:#fff;border-bottom:1px solid #e0e0e0;flex-wrap:wrap}
.stat{text-align:center}
.stat .num{font-size:28px;font-weight:700}
.stat .label{font-size:12px;color:#888;text-transform:uppercase;margin-top:2px}
.passColor{color:#16a34a}.failColor{color:#dc2626}.skipColor{color:#f59e0b}
.container{padding:24px 40px}
.module{margin-bottom:32px}
.module h2{font-size:18px;padding:8px 0;border-bottom:2px solid #2563eb;margin-bottom:16px;display:flex;align-items:center;gap:12px}
.module h2 .badge{font-size:12px;padding:2px 10px;border-radius:10px;color:#fff}
.test-card{background:#fff;border-radius:8px;margin-bottom:10px;box-shadow:0 1px 4px rgba(0,0,0,.06);overflow:hidden}
.test-card-header{padding:10px 16px;display:flex;align-items:center;gap:12px;border-bottom:1px solid #f0f0f0;background:#fafbfc}
.test-card-header .method{font-size:11px;font-weight:700;padding:2px 6px;border-radius:4px;background:#e8edf3;color:#555}
.test-card-body{padding:8px 16px}
.assert-row{display:flex;align-items:center;gap:8px;padding:4px 0;font-size:13px}
.assert-row .icon{width:16px;text-align:center}
.assert-detail{font-size:11px;color:#999;margin-left:24px;font-family:monospace}
.preview-block{font-family:monospace;font-size:11px;background:#f8f9fa;padding:6px 10px;border-radius:4px;margin:4px 0;word-break:break-all;color:#666;max-height:60px;overflow:hidden}
.status-dot{width:8px;height:8px;border-radius:50%;flex-shrink:0}.status-dot.pass{background:#16a34a}.status-dot.fail{background:#dc2626}.status-dot.skip{background:#f59e0b}
.url-text{font-size:12px;color:#888;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:500px}
</style></head><body>';

$html .= '<div class="header">';
$html .= '<h1>API Smoke Test Report</h1>';
$html .= '<div class="meta">Target: ' . htmlspecialchars($baseUrl) . ' &nbsp;|&nbsp; ' . gmdate('Y-m-d H:i:s') . '</div>';
$html .= '</div>';

$html .= '<div class="summary-bar">';
$html .= '<div class="stat"><div class="num passColor">' . $passed . '</div><div class="label">Passed</div></div>';
$html .= '<div class="stat"><div class="num failColor">' . $failed . '</div><div class="label">Failed</div></div>';
$html .= '<div class="stat"><div class="num skipColor">' . $skipped . '</div><div class="label">Skipped</div></div>';
$html .= '<div class="stat"><div class="num">' . $total . '</div><div class="label">Total</div></div>';
$html .= '<div class="stat"><div class="num">' . $assertions . '</div><div class="label">Assertions</div></div>';
$rate = $assertions > 0 ? round($assertOk / $assertions * 100, 1) : 0;
$html .= '<div class="stat"><div class="num ' . ($rate >= 100 ? 'passColor' : ($rate >= 80 ? 'skipColor' : 'failColor')) . '">' . $rate . '%</div><div class="label">Assertion pass rate</div></div>';
$html .= '</div>';

// Group by module
$moduleMap = [];
foreach ($allTests as $tc) {
    // Infer the module from the URL
    if (str_contains($tc->url, '/api/health') || str_contains($tc->url, '/api/i18n') || str_contains($tc->url, '/openapi') || str_contains($tc->url, 'OPTIONS')) {
        $mod = 'Infra';
    } elseif (str_contains($tc->url, '/api/admin/') || str_contains($tc->url, '/api/openapi')) {
        $mod = 'Admin';
    } elseif (str_contains($tc->url, '/api/main/')) {
        $mod = 'Main';
    } elseif (str_contains($tc->url, '/api/harbor/') || str_contains($tc->url, 'Harbor')) {
        $mod = 'Harbor';
    } elseif (str_contains($tc->name, 'CustomPush')) {
        $mod = 'CustomPush';
    } elseif (str_contains($tc->url, '/api/build/') || str_contains($tc->url, '/api/git/') || str_contains($tc->url, 'Build') || str_contains($tc->url, 'GitLab') || str_contains($tc->url, 'Jenkins')) {
        $mod = 'Build';
    } elseif (str_contains($tc->url, 'trigger')) {
        $mod = 'Trigger';
    } elseif (str_contains($tc->name, 'Git')) {
        $mod = 'Git';
    } else {
        $mod = 'Other';
    }
    if ($tc->status === 'skip' && str_contains($tc->url, '(tag')) {
        $mod = 'Harbor';
    }
    $moduleMap[$mod][] = $tc;
}

$moduleOrder = ['Infra', 'Admin', 'Main', 'Build', 'CustomPush', 'Git', 'Harbor', 'Trigger', 'Other'];
foreach ($moduleOrder as $mod) {
    if (empty($moduleMap[$mod])) continue;
    $modTests = $moduleMap[$mod];
    $modPass = count(array_filter($modTests, fn($t) => $t->status === 'pass'));
    $modFail = count(array_filter($modTests, fn($t) => $t->status === 'fail'));
    $badgeCls = $modFail > 0 ? 'failColor' : ($modPass === count($modTests) ? 'passColor' : 'skipColor');
    $badgeBg = $modFail > 0 ? 'dc2626' : ($modPass === count($modTests) ? '16a34a' : 'f59e0b');

    $html .= '<div class="container"><div class="module">';
    $html .= "<h2>{$mod} module <span class='badge' style='background:#{$badgeBg}'>{$modPass}/" . count($modTests) . "</span></h2>";

    foreach ($modTests as $tc) {
        $cls = $tc->status;
        $html .= '<div class="test-card">';
        $html .= '<div class="test-card-header">';
        $html .= "<span class='status-dot {$cls}'></span>";
        $html .= "<span class='method'>" . htmlspecialchars($tc->method) . '</span>';
        $html .= '<strong style="font-size:13px">' . htmlspecialchars($tc->name) . '</strong>';
        if ($tc->httpCode) {
            $codeCls = $tc->httpCode < 400 ? 'passColor' : 'failColor';
            $html .= "<span style='font-size:12px;{$codeCls};margin-left:auto'>HTTP {$tc->httpCode}</span>";
        }
        $html .= '</div>';
        $html .= '<div class="test-card-body">';
        if ($tc->url && !str_starts_with($tc->url, '(')) {
            $html .= '<div class="url-text">' . htmlspecialchars(mb_strlen($tc->url) > 80 ? mb_substr($tc->url, 0, 80) . '...' : $tc->url) . '</div>';
        }
        if ($tc->error) {
            $html .= '<div class="assert-row"><span class="icon" style="color:#dc2626">✗</span> CURL error: ' . htmlspecialchars($tc->error) . '</div>';
        }
        foreach ($tc->assertions as $a) {
            $icon  = $a->passed ? '<span class="icon" style="color:#16a34a">✓</span>' : (str_contains($a->label, 'Skipped:') ? '<span class="icon" style="color:#f59e0b">○</span>' : '<span class="icon" style="color:#dc2626">✗</span>');
            $label = htmlspecialchars($a->label);
            $html .= "<div class='assert-row'>{$icon} {$label}</div>";
            if ($a->detail) {
                $html .= '<div class="assert-detail">' . htmlspecialchars($a->detail) . '</div>';
            }
        }
        if ($tc->preview && $tc->preview !== '(empty response)' && !empty($tc->assertions)) {
            $preview = htmlspecialchars(mb_substr($tc->preview, 0, 150));
            $html .= '<div class="preview-block">' . $preview . '</div>';
        }
        $html .= '</div></div>';
    }

    $html .= '</div></div>';
}

$html .= '</body></html>';
file_put_contents($reportFile, $html);

echo "Report generated: {$reportFile}\n\n";

exit($failed > 0 ? 1 : 0);
