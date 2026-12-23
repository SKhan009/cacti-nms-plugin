<?php
/** Temporary HTTP access is opt-in on the collector. No credentials in this policy. */
function icct_nms_ssh_http_test(): array
{
    $path = '/etc/icct-nms-ssh-http-test.json';
    if (PHP_OS_FAMILY !== 'Linux' || !is_file($path) || is_link($path) ||
        fileowner($path) !== 0 || (fileperms($path) & 0022) || !is_readable($path)) {
        return [];
    }
    $policy = json_decode((string) @file_get_contents($path, false, null, 0, 1024), true);
    return is_array($policy) ? $policy : [];
}

function icct_nms_ssh_browser_origin(string $configured, array $server, array $test, int $now): string
{
    $tls = !empty($server['HTTPS']) && strtolower($server['HTTPS']) !== 'off';
    $expected = strtolower($configured);
    if (!$tls) {
        $http = $test['origin'] ?? '';
        if (!is_int($test['expires'] ?? null) || $test['expires'] <= $now ||
            !is_string($http) || !preg_match('~^http://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?$~D', $http) ||
            strtolower((string) parse_url($http, PHP_URL_HOST)) !== strtolower((string) parse_url($configured, PHP_URL_HOST))) {
            throw new RuntimeException('Use the configured HTTPS address. SSH HTTP test access is off or expired.');
        }
        $expected = strtolower($http);
    }
    $scheme = $tls ? 'https://' : 'http://';
    $defaultPort = $tls ? ':443' : ':80';
    $normalize = static function (string $origin) use ($defaultPort): string {
        return str_ends_with($origin, $defaultPort) ? substr($origin, 0, -strlen($defaultPort)) : $origin;
    };
    $expected = $normalize($expected);
    $actual = $normalize($scheme . strtolower($server['HTTP_HOST'] ?? ''));
    $origin = strtolower($server['HTTP_ORIGIN'] ?? '');
    if (!hash_equals($expected, $actual) ||
        ($origin !== '' && !hash_equals($expected, $normalize($origin))) ||
        (!$tls && ($server['REQUEST_METHOD'] ?? '') !== 'GET' && $origin === '')) {
        throw new RuntimeException('SSH request origin rejected.');
    }
    return $expected;
}
