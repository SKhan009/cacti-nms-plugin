<?php
// Cacti owns authentication and sessions. Chat deliberately uses the local database afterward.
$auth_json = isset($_GET['api']);
require dirname(__DIR__, 2) . '/shared/services/auth.php';
function chat_h($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function chat_upload_limit(): int {
    $bytes=static function($value) { $value=trim($value);$suffix=strtolower(substr($value,-1));return (int)$value*(['k'=>1024,'m'=>1048576,'g'=>1073741824][$suffix] ?? 1); };
    return max(0,min(\IcctChat\Protocol::MAX_FILE,$bytes(ini_get('upload_max_filesize')) ?: PHP_INT_MAX,($bytes(ini_get('post_max_size')) ?: PHP_INT_MAX)-65536));
}
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');

try {
    require_once __DIR__ . '/../services/database.php';
    require_once __DIR__ . '/../services/Store.php';
    require_once __DIR__ . '/../services/Pairing.php';
    require_once __DIR__ . '/../services/servers.php';
    require_once __DIR__ . '/../services/AttachmentSafety.php';
    if (!api_plugin_is_enabled('icct_nms') || empty($_SESSION['sess_user_id']) || (int)$_SESSION['sess_user_id'] === (int)get_guest_account()) {
        throw new RuntimeException('Sign in with an enabled Cacti account to use Chat.');
    }
    $store = new \IcctChat\Store(\IcctChat\localDatabase($config['base_path']));
    $userId = (int)$_SESSION['sess_user_id'];
    $user = $store->user($userId);
    $node = $store->node();
    $admin = is_realm_allowed(26);
    $pairing = $admin ? new \IcctChat\Pairing($store) : null;
    if ($_SERVER['REQUEST_METHOD']==='GET' && isset($_GET['attachment'])) {
        // Old attachment URLs also enter the preview flow; GET never sends a download.
        header('Location: chat.php?preview_attachment='.max(0,(int)$_GET['attachment']).'#chatting',true,303);exit;
    }
    if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action'] ?? '')==='download_attachment') {
        if (!csrf_check_tokens($_POST['__csrf_magic'] ?? '')) throw new InvalidArgumentException('Session expired. Reopen the attachment preview.');
        $seq=(int)($_POST['attachment'] ?? 0);$grant=$_SESSION['icct_chat_previews'][$seq] ?? null;
        $ticket=(string)($_POST['preview_token'] ?? '');
        if (!$grant || $grant['user']!==$userId || $grant['expires']<time() || !hash_equals($grant['token'],$ticket)) throw new InvalidArgumentException('Open the attachment preview before downloading.');
        $file=$store->download($userId,$seq);
        if (!hash_equals($grant['hash'],$file['sha256'])) throw new InvalidArgumentException('File changed. Reopen the preview.');
        try { \IcctChat\AttachmentSafety::inspect($file); } catch (RuntimeException $error) { throw new InvalidArgumentException($error->getMessage()); }
        unset($_SESSION['icct_chat_previews'][$seq]);session_write_close();
        header('Content-Type: application/octet-stream');
        header("Content-Disposition: attachment; filename=\"attachment\"; filename*=UTF-8''".rawurlencode($file['filename']));
        header('Content-Length: '.$file['size']);
        header("Content-Security-Policy: sandbox; default-src 'none'");
        echo $file['content'];exit;
    }
    if (isset($_GET['api'])) {
        header('Content-Type: application/json; charset=utf-8');
        $action = $_POST['action'] ?? 'state';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0)>0) throw new InvalidArgumentException('Message or attachment exceeds the server HTTP request limit. Reduce the upload size.');
            if (!csrf_check_tokens($_POST['__csrf_magic'] ?? '')) throw new InvalidArgumentException('Session token expired. Reload Chat.');
            if ($action === 'send') {
                $attachment=null;
                if (isset($_FILES['attachment']) && $_FILES['attachment']['error']!==UPLOAD_ERR_NO_FILE) {
                    $file=$_FILES['attachment'];
                    if ($file['error']!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) || $file['size']>\IcctChat\Protocol::MAX_FILE) throw new InvalidArgumentException('Attachment upload failed or exceeds the server upload limit.');
                    $attachment=['name'=>$file['name'],'data'=>file_get_contents($file['tmp_name'])];
                }
                $result = ['id'=>$store->enqueue($userId, (string)($_POST['node'] ?? ''), (int)($_POST['user'] ?? 0),
                    (string)($_POST['body'] ?? ''), (string)($_POST['id'] ?? ''), $attachment)];
            } elseif ($action === 'retry') {
                $store->retry($userId,(string)($_POST['id'] ?? ''));$result=['saved'=>true];
            } elseif ($action === 'read') {
                $ids=json_decode((string)($_POST['sequences'] ?? '[]'),true);
                if (!is_array($ids)) throw new InvalidArgumentException('Invalid read receipt.');
                $store->markRead($userId,(string)($_POST['node'] ?? ''),(int)($_POST['user'] ?? 0),$ids);$result=['saved'=>true];
            } elseif ($admin && $action === 'request') {
                $result = ['id'=>$pairing->request($_POST)];
            } elseif ($admin && in_array($action, ['accept_request','reject_request'], true)) {
                $pairing->decide((string)($_POST['request_id'] ?? ''), $action === 'accept_request', $_POST);
                $result = ['saved'=>true];
            } elseif ($admin && $action === 'disable_peer') {
                $store->query('UPDATE plugin_icct_chat_peers SET enabled=0 WHERE node_id=?', [(string)($_POST['node_id'] ?? '')]);
                $result = ['saved'=>true];

            } else {
                http_response_code(403);
                throw new InvalidArgumentException('This action is not allowed.');
            }
        } elseif ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['preview_attachment'])) {
            $seq=(int)$_GET['preview_attachment'];
            $file=$store->download($userId,$seq);
            unset($_SESSION['icct_chat_previews'][$seq]);
            try {
                $checked=\IcctChat\AttachmentSafety::inspect($file);
                $result=\IcctChat\AttachmentSafety::preview($file,$checked);
                foreach ($_SESSION['icct_chat_previews'] ?? [] as $id=>$grant) if ($grant['expires']<time()) unset($_SESSION['icct_chat_previews'][$id]);
                if (count($_SESSION['icct_chat_previews'] ?? [])>=20) $_SESSION['icct_chat_previews']=[];
                $ticket=bin2hex(random_bytes(32));
                $_SESSION['icct_chat_previews'][$seq]=['user'=>$userId,'hash'=>$file['sha256'],'token'=>$ticket,'expires'=>time()+300];
                $result+=['allowed'=>true,'preview_token'=>$ticket];
            } catch (RuntimeException $error) {
                $result=['allowed'=>false,'filename'=>$file['filename'],'size'=>(int)$file['size'],'reason'=>$error->getMessage()];
            }
        } elseif ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['alarms'])) {
            require_once __DIR__ . '/../../shared/services/bootstrap.php';
            require_once __DIR__ . '/../../inventory/services/inventory.php';
            require_once __DIR__ . '/../../graphs/services/graph_service.php';
            require_once __DIR__ . '/../services/alarms.php';
            icct_nms_backend();
            $result = icct_chat_alarm_listing(max(0,(int)($_GET['device'] ?? 0)), (string)($_GET['alarm_ticket'] ?? 'All'));
        } elseif ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $peers = $store->peers();
            if (!$admin) foreach ($peers as &$peer) { unset($peer['address'], $peer['port']); } unset($peer);
            $result = ['node'=>$node, 'server_time'=>time(), 'me'=>$user, 'admin'=>$admin, 'peers'=>$peers, 'users'=>$store->users(),
                'remote_users'=>$store->query('SELECT node_id,user_id,username,full_name FROM plugin_icct_chat_users')->fetchAll(),
                'conversations'=>$store->conversations($userId), 'unread'=>$store->unreadConversations($userId),
                'server_locations'=>icct_chat_server_locations($node,$peers), 'upload_limit'=>chat_upload_limit(), 'token'=>csrf_get_tokens()];
            if ($admin) { $result['connection_id']=$pairing->connectionId(); $result['requests']=$pairing->listing(); }
            if (isset($_GET['node'], $_GET['user'])) {
                $result['messages'] = $store->messages($userId, (string)$_GET['node'], (int)$_GET['user'], max(0,(int)($_GET['before'] ?? 0)));
            }
        } else {
            throw new InvalidArgumentException('Unsupported request method.');
        }
        session_write_close();
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        exit;
    }
    $token = csrf_get_tokens();
    session_write_close();
    $chatRenderLevel = ob_get_level();
    ob_start();
    require __DIR__ . '/../templates/chat.php';
    ob_end_flush();
 } catch (Throwable $error) {
    if (isset($chatRenderLevel)) {
        while (ob_get_level() > $chatRenderLevel) ob_end_clean();
    }
    // Log failure location and class, never message bodies, credentials or keys.
    error_log('ICCT NMS Chat: ' . get_class($error) . ' at ' . $error->getFile() . ':' . $error->getLine());
    if (http_response_code() < 400) http_response_code($error instanceof InvalidArgumentException ? 400 : 503);
    $message = $error instanceof InvalidArgumentException ? $error->getMessage() : 'Chat is unavailable. Ask an administrator to install Chat on this server and check the local database.';
    if (isset($_GET['api'])) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error'=>$message]);
    } else {
        echo '<!doctype html><meta charset="utf-8"><title>Chat unavailable</title><h1>Chat unavailable</h1><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';
    }
    exit;
}

