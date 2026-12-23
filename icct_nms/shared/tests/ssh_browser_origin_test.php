<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../../protocols/ssh/browser_origin.php';
$https = 'https://collector.example:8443';
$http = 'http://collector.example:8080';
$policy = ['origin' => $http, 'expires' => 101];
$post = ['REQUEST_METHOD'=>'POST', 'HTTP_HOST'=>'collector.example:8080', 'HTTP_ORIGIN'=>$http];
$secure = ['HTTPS'=>'on', 'HTTP_HOST'=>'collector.example:8443','HTTP_ORIGIN'=>$https] + $post;
$persistent = ['origin'=>$http, 'persistent'=>true];
$cases = [
    [$post, $persistent, 999999, $http],
    [$post, ['persistent'=>'true'] + $persistent, 100, null],
    [$post, $persistent + $policy, 102, null],
    [['HTTP_ORIGIN'=>$https] + $post, $persistent, 100, null],
    [$secure, [], 100, $https],
    [$secure, $policy, 102, $https],
    [$post, $policy, 100, $http],
    [$post, [], 100, null],
    [$post, $policy, 101, null],
    [['HTTP_ORIGIN'=>''] + $post, $policy, 100, null],
    [['HTTP_ORIGIN'=>'', 'REQUEST_METHOD'=>'GET'] + $post, $policy, 100, $http],
    [['HTTP_ORIGIN'=>'null'] + $post, $policy, 100, null],
    [['HTTP_ORIGIN'=>$https] + $post, $policy, 100, null],
    [['HTTP_HOST'=>'collector.example:8081'] + $post, $policy, 100, null],
    [['HTTP_HOST'=>'wrong.example','HTTP_ORIGIN'=>'http://wrong.example'] + $post,
        ['origin'=>'http://wrong.example'] + $policy, 100, null],
    [['HTTP_X_FORWARDED_PROTO'=>'https'] + $post, [], 100, null],
    [['HTTP_ORIGIN'=>$http] + $secure, $policy, 100, null],
    [['HTTP_HOST'=>'collector.example:80','HTTP_ORIGIN'=>'http://collector.example'] + $post,
        ['origin'=>'http://collector.example'] + $policy, 100, 'http://collector.example'],
];
foreach ($cases as $i => [$request,$settings,$now,$expected]) {
    try { $result = icct_nms_ssh_browser_origin($https,$request,$settings,$now); }
    catch (RuntimeException $e) { $result = null; }
    if ($expected !== $result) throw new Exception('SSH origin test failed at case ' . $i);
}
echo "PASS: SSH origin, HTTPS, temporary HTTP, ports, expiration and cross-origin checks.\n";
