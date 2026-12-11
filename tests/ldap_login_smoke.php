<?php
/**
 * LDAP login smoke test: verifies LdapService::authenticate() end-to-end with a mock LDAP server.
 *
 * Prerequisites:
 *   1) start the mock server: cd tests/ldap-mock && npm install && node server.js 1389
 *   2) run this script: php tests/ldap_login_smoke.php
 *
 * Covers the full admin search flow: connect, admin bind, search(uid), user bind.
 * No real OpenLDAP or extra mock library is needed; ext-ldap is the only dependency.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Service\LdapService;
use App\Service\Settings;

const LDAP_HOST = '127.0.0.1';
const LDAP_PORT = 1389;

$config = new Settings([
    'ldap' => [
        'enabled'       => true,
        'host'          => LDAP_HOST,
        'port'          => LDAP_PORT,
        'base_dn'       => 'dc=example,dc=com',
        'bind_dn'       => 'cn=admin,dc=example,dc=com',
        'bind_password' => 'adminpass',
        'user_filter'   => '(uid=%s)',
        'attrs'         => ['uid', 'cn', 'mail', 'dn'],
    ],
]);

$service = new LdapService($config);

$pass = 0;
$fail = 0;

function check(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  \033[32m✔\033[0m {$name}\n";
    } else {
        $fail++;
        echo "  \033[31m✘\033[0m {$name}" . ($detail !== '' ? "  → {$detail}" : '') . "\n";
    }
}

echo "LDAP login smoke test (ext-ldap loaded: " . (extension_loaded('ldap') ? 'yes' : 'no') . ")\n";
echo "Target: ldap://" . LDAP_HOST . ':' . LDAP_PORT . "\n\n";

if (!extension_loaded('ldap')) {
    echo "\033[31mext-ldap is not installed; this smoke test cannot run.\033[0m\n";
    exit(2);
}

// 1) correct password: login succeeds and returns the DN and attributes
$r = $service->authenticate('alice', 'alicepass');
check('alice logs in with the correct password', ($r['ok'] ?? false) === true, json_encode($r));
if ($r['ok'] ?? false) {
    check(
        'returned DN is correct',
        strtolower((string)($r['dn'] ?? '')) === 'cn=alice,ou=users,dc=example,dc=com',
        $r['dn'] ?? '(none)'
    );
    check(
        'mail attribute is read back',
        ($r['attrs']['mail'] ?? '') === 'alice@example.com',
        var_export($r['attrs'] ?? null, true)
    );
}

// 2) wrong password: ldap_bind_failed (not user_not_found; the user is found before password validation)
$r = $service->authenticate('alice', 'wrongpass');
check('alice wrong password → ldap_bind_failed', ($r['error'] ?? '') === 'ldap_bind_failed', json_encode($r));

// 3) non-existent user: ldap_user_not_found
$r = $service->authenticate('ghost', 'whatever');
check('ghost does not exist → ldap_user_not_found', ($r['error'] ?? '') === 'ldap_user_not_found', json_encode($r));

// 4) empty credentials: empty_credentials
$r = $service->authenticate('', '');
check('empty credentials → empty_credentials', ($r['error'] ?? '') === 'empty_credentials', json_encode($r));

// 5) the second user bob can also log in (verifies the search filter is not hardcoded to alice)
$r = $service->authenticate('bob', 'bobpass');
check('bob logs in with the correct password', ($r['ok'] ?? false) === true, json_encode($r));

echo "\nResult: {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
