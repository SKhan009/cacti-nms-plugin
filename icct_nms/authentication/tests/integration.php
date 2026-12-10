<?php
/** CLI only; settings, cache and account changes are rolled back. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}
set_exception_handler(static function (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
});
ob_start();
chdir($argv[1] ?? '');
require 'include/cli_check.php';
$config['url_path'] = $config['url_path'] ?? '/cacti/';
require_once __DIR__ . '/../../shared/services/bootstrap.php';
icct_nms_backend();
require_once __DIR__ . '/../services/settings.php';
function auth_test($ok, $message)
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS $message\n";
}
$original = icct_auth_values();
$input = $original;
foreach (icct_auth_sections() as $section) {
    foreach ($section['fields'] as $name => $field) {
        if ($field['method'] === 'textbox_password') {
            $input[$name] = $input[$name . '_confirm'] = '';
        }
    }
}
$_SESSION['sess_user_id'] = 0;
db_execute('START TRANSACTION');
try {
    $values = icct_auth_validate($input);
    auth_test(
        !isset($values['ldap_specific_password']),
        'Blank LDAP password preserves saved secret',
    );
    $values['secpass_minlen'] = (string) (((int) $values['secpass_minlen'] % 98) + 1);
    icct_auth_write($values);
    auth_test(
        (string) db_fetch_cell("SELECT value FROM settings WHERE name='secpass_minlen'") ===
            $values['secpass_minlen'],
        'Save writes native settings',
    );
    auth_test(
        icct_auth_revision(icct_auth_values()) !== icct_auth_revision($original),
        'Detect concurrent settings changes',
    );
    foreach (
        [
            ['auth_method' => '999'],
            ['secpass_minlen' => '-1'],
            ['ldap_port' => '65536'],
            ['auth_cache_enabled' => []],
            ['ldap_specific_password' => 'test', 'ldap_specific_password_confirm' => 'different'],
        ]
        as $invalid
    ) {
        try {
            icct_auth_validate(array_replace($input, $invalid));
            throw new RuntimeException('Invalid input accepted');
        } catch (InvalidArgumentException $expected) {
            auth_test(true, 'Reject invalid ' . array_key_first($invalid));
        }
    }
    $values['auth_method'] = '2';
    icct_auth_write($values);
    auth_test(
        (int) db_fetch_cell('SELECT COUNT(*) FROM user_auth_cache') === 0,
        'Basic authentication clears cached tokens',
    );
} finally {
    db_execute('ROLLBACK');
    kill_session_var('sess_config_array');
}
auth_test(
    icct_auth_values() === $original,
    'All live authentication settings unchanged after rollback',
);

require_once __DIR__ . '/../../user_groups/services/view.php';
$sections = icct_auth_sections();
foreach ($sections as &$section) {
    $section['fields'] = icct_groups_prepare_fields(['fields' => $section['fields']], $original)[
        'fields'
    ];
}
unset($section);
$url = '/cacti/plugins/icct_nms/authentication/controllers/authentication.php';
$errorMessage = $notice = '';
$revision = icct_auth_revision($original);
ob_start();
require __DIR__ . '/../templates/settings.php';
$html = ob_get_clean();
foreach (array_keys($original) as $name) {
    auth_test(str_contains($html, 'name="' . $name . '"'), 'Render native field ' . $name);
}
auth_test(
    str_contains($html, 'name="ldap_specific_password_confirm"'),
    'Render LDAP password confirmation',
);
$dom = new DOMDocument();
$previousErrors = libxml_use_internal_errors(true);
$dom->loadHTML($html);
libxml_clear_errors();
libxml_use_internal_errors($previousErrors);
$xpath = new DOMXPath($dom);
$password = $xpath->query('//input[@name="ldap_specific_password"]')->item(0);
auth_test(
    $password && $password->getAttribute('value') === '',
    'Saved LDAP secret is not rendered',
);
ob_end_flush();
