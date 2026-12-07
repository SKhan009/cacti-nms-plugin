<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../services/Store.php';
use IcctChat\Store;
use IcctChat\Protocol;
$db=new PDO('mysql:host=localhost;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$name='icct_chat_test_'.bin2hex(random_bytes(5));
$db->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
try {
    $db->exec("USE `$name`");$store=new Store($db);$store->install('Preview test');$local=$store->node()['node_id'];$remote=Protocol::id();
    $insert=function($fromNode,$fromUser,$toNode,$toUser,$body)use($store){
        $store->query("INSERT INTO plugin_icct_chat_messages(message_id,source_node,source_user,source_name,target_node,target_user,target_name,body,status,created_at,received_at) VALUES(?,?,?,?,?,?,?,?,'delivered',?,?)",
            [Protocol::id(),$fromNode,$fromUser,'sender'.$fromUser,$toNode,$toUser,'target'.$toUser,$body,time(),time()]);
    };
    $insert($local,1,$remote,2,'Older outgoing');$insert($local,1,$remote,2,'Latest outgoing');
    $insert($remote,2,$local,1,'Latest incoming');$insert($local,3,$remote,2,'Private to user three');
    $insert($remote,1,$local,4,'Remote user one is not local user one');
    $rows=$store->conversations(1);
    if(count($rows)!==2 || $rows[0]['body']!=='Latest incoming' || $rows[1]['body']!=='Latest outgoing')throw new RuntimeException('Preview ordering/latest message failure');
    if($store->conversations(5)!==[])throw new RuntimeException('Conversation privacy failure');
    if(count($store->conversations(3))!==1 || $store->conversations(3)[0]['body']!=='Private to user three')throw new RuntimeException('User isolation failure');
    if(!isset($rows[0]['created_at'],$rows[0]['last_seq'],$rows[0]['status']))throw new RuntimeException('Preview metadata missing');
    $unread=$store->unreadConversations(1);
    if(count($unread)!==1 || $unread[0]['node']!==$remote || (int)$unread[0]['user']!==2 || (int)$unread[0]['count']!==1)throw new RuntimeException('Unread count must include only incoming messages for this local user');
    $insert($local,1,$remote,2,'Reply does not mark incoming as read');
    if((int)$store->unreadConversations(1)[0]['count']!==1)throw new RuntimeException('Reply hid unread incoming message');
    $insert($local,2,$local,1,'Local user message');
    if(count($store->unreadConversations(1))!==2)throw new RuntimeException('Local and remote identities must stay separate');
    $db->exec("CREATE TABLE user_auth(id INT PRIMARY KEY,username VARCHAR(50),full_name VARCHAR(100),enabled VARCHAR(2));
        CREATE TABLE settings(name VARCHAR(100),value VARCHAR(100));
        CREATE TABLE plugin_realms(id INT,plugin VARCHAR(100),file VARCHAR(100));
        CREATE TABLE user_auth_realm(user_id INT,realm_id INT);
        CREATE TABLE user_auth_group_members(user_id INT,group_id INT);
        CREATE TABLE user_auth_group(id INT,enabled VARCHAR(2));
        CREATE TABLE user_auth_group_realm(group_id INT,realm_id INT);
        INSERT INTO plugin_realms VALUES(1,'icct_nms','chat.php');
        INSERT INTO user_auth_realm VALUES(1,101);
        INSERT INTO user_auth VALUES(1,'reader','Reader','on')");
    $messages=$store->messages(1,$remote,2);$sequences=array_column($messages,'seq');
    $store->markRead(1,$remote,2,$sequences);
    $unread=$store->unreadConversations(1);
    if(count($unread)!==1 || $unread[0]['node']!==$local)throw new RuntimeException('Read acknowledgement must clear only the selected conversation');
    if($store->unreadConversations(5)!==[] || count($store->unreadConversations(4))!==1)throw new RuntimeException('Unread user isolation failure');
    echo "PASS: latest conversations, user isolation, incoming unread counts, replies, local/remote identities and read acknowledgement.\n";
} finally { $db->exec("DROP DATABASE `$name`"); }
