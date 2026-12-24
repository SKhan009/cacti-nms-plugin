<?php
require __DIR__.'/../../protocols/ssh/browser_origin.php';
function icct_backend_ssh_config() {
    if (empty($GLOBALS['testOrigin'])) throw new RuntimeException('missing');
    return ['origin' => $GLOBALS['testOrigin']];
}
function icct_nms_input($label, $name, ...$unused) { echo "field-$name"; }
function icct_nms_select(...$unused) {}
function icct_nms_token() {}
function icct_nms_h($text) { return htmlspecialchars($text); }
function checkForm($host, $tls, $allowed) {
    $_SERVER = ['HTTP_HOST'=>$host, 'HTTPS'=>$tls ? 'on' : 'off', 'REQUEST_METHOD'=>'GET'];
    $ssh = [];
    $protocolDraft = ['ssh'];
    $protocolPresetHelp = static function () {};
    $failedProtocol = '';
    $wizard = true;
    $presetMode = false;
    ob_start();
    include __DIR__.'/../../protocols/ssh/templates/settings.php';
    $html = ob_get_clean();
    foreach (['field-secret', 'field-username', 'name="key_file"'] as $item) {
        if (str_contains($html, $item) !== $allowed) throw new RuntimeException("Unexpected $item on $host");
    }
}
checkForm('localhost', false, false);
$testOrigin = 'https://192.0.2.7';
checkForm('localhost', false, false);
checkForm('localhost', true, false);
checkForm('192.0.2.7', true, true);
$testOrigin = 'https://localhost';
checkForm('localhost', false, false);
checkForm('localhost', true, true);
checkForm('192.0.2.7', true, false);
echo "SSH form checks passed\n";
