<?php
@ini_set('display_errors', '0');
error_reporting(0);
header('Content-Type: application/json; charset=utf-8');

// Preferir el mismo directorio de sesiones local que auth.php para evitar discrepancias
$sessionsDir = __DIR__ . '/sessions';
if (!is_dir($sessionsDir)) @mkdir($sessionsDir, 0755, true);
if (is_dir($sessionsDir) && is_writable($sessionsDir)) {
    @session_save_path($sessionsDir);
}

// session cookie params coherentes con auth.php
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
$lifetime = 0;
// Normalizar host (quitar puerto) para que coincida con auth.php
$host = $_SERVER['HTTP_HOST'] ?? '';
$domain = preg_replace('/:\d+$/', '', $host);
$cookieParams = [
    'lifetime' => $lifetime,
    'path' => '/',
    'domain' => $domain,
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax'
];
if (PHP_VERSION_ID >= 70300) {
    session_set_cookie_params($cookieParams);
} else {
    session_set_cookie_params($cookieParams['lifetime'], $cookieParams['path'].'; samesite='.$cookieParams['samesite'], $cookieParams['domain'], $cookieParams['secure'], $cookieParams['httponly']);
}
session_start();

// --- ADICION: logging y modo debug ---
$LOG_FILE = __DIR__ . '/auth-verify.log';
function av_log($msg) {
    global $LOG_FILE;
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    $line = '['.date('c').'] ['.$ip.'] ['.$uri.'] '.$msg."\n";
    @file_put_contents($LOG_FILE, $line, FILE_APPEND | LOCK_EX);
}

// logear handler y save_path
av_log("SESSION HANDLER: " . ini_get('session.save_handler') . " | session_save_path: " . session_save_path());

// Registrar cabecera Cookie cruda y detectar multiples PHPSESSID (posible causa)
$rawCookieHeader = $_SERVER['HTTP_COOKIE'] ?? '';
av_log("REQUEST START - Raw Cookie header: " . $rawCookieHeader);
if ($rawCookieHeader !== '') {
    preg_match_all('/PHPSESSID=([^;\\s]+)/', $rawCookieHeader, $matches);
    if (!empty($matches[1]) && count($matches[1]) > 1) {
        av_log("WARNING: Múltiples PHPSESSID detectadas en Cookie header: " . json_encode($matches[1]));
    }
}

// registrar petición inicial (headers/cookies/session id)
$headers = function_exists('getallheaders') ? @getallheaders() : [];
@av_log("REQUEST START - Headers: " . @json_encode($headers));
@av_log("REQUEST START - Cookies: " . @json_encode($_COOKIE));
@av_log("REQUEST START - Session ID: " . session_id());
@av_log("REQUEST START - _SESSION keys: " . @json_encode(array_keys($_SESSION ?? [])));

$savePath = session_save_path() ?: sys_get_temp_dir();
$sessionFile = rtrim($savePath, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . session_id();
av_log("SESSION SAVE PATH: " . $savePath . " | session_file=" . $sessionFile . " | exists=" . (is_file($sessionFile) ? 'yes' : 'no'));

// si _SESSION está vacío y el fichero existe leer y loguear su contenido para diagnóstico
$enableDebug = isset($_GET['debug']) && ($_GET['debug'] === '1' || $_GET['debug'] === 'true');
if (empty($_SESSION) && is_file($sessionFile)) {
    $raw = @file_get_contents($sessionFile);
    $len = ($raw === false) ? 'read_error' : strlen($raw);
    av_log("SESSION FILE RAW LEN: " . $len);
    if ($raw !== false && $len > 0) {
        // intentar decodificar para ver si contiene datos
        $decodedOk = false;
        $snapshot = null;
        try {
            // session_decode modifica $_SESSION; hacemos en una sesión temporal para no alterar estado global
            // duplicamos la sesión actual, decodificamos en memoria y luego limpiamos
            $backup = $_SESSION;
            $decodedOk = @session_decode($raw) ? true : false;
            $snapshot = array_keys($_SESSION);
            // restaurar (no persistir cambios)
            $_SESSION = $backup;
        } catch (\Throwable $e) {
            av_log("session_decode error: " . $e->getMessage());
        }
        av_log("session_decode returned: " . ($decodedOk ? 'true' : 'false') . " | keys:" . json_encode($snapshot));
    } else {
        av_log("SESSION FILE READ vacío o no legible para id=" . session_id());
    }
}

// Si hay sesión, devolver detalles mínimos
if (isset($_SESSION['user']) && !empty($_SESSION['user']['email'])) {
    $role = !empty($_SESSION['user']['role']) ? $_SESSION['user']['role'] : 'user';
    $user = [
        'email' => $_SESSION['user']['email'],
        'role' => $role,
        'permissions' => [
            'change_password' => true,
            'admin_set_password' => ($role === 'admin')
        ]
    ];
    if (!empty($_SESSION['user']['folder'])) $user['folder'] = $_SESSION['user']['folder'];

    av_log("AUTH OK - user=" . ($user['email'] ?? '') . " role=" . ($user['role'] ?? ''));

    if ($enableDebug) {
        // devolver información adicional útil para debugging
        echo json_encode([
            'success' => true,
            'user' => $user,
            'debug' => [
                'cookies' => $_COOKIE,
                'session_id' => session_id(),
                'session' => $_SESSION,
                'headers' => $headers
            ]
        ]);
        exit;
    }

    echo json_encode(['success' => true, 'user' => $user]);
    exit;
}

// No autenticado -> loguear motivo
av_log("AUTH FAIL - no session user found. _SESSION=" . @json_encode($_SESSION));
if ($enableDebug) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'message' => 'No autenticado',
        'debug' => [
            'cookies' => $_COOKIE,
            'session_id' => session_id(),
            'session' => $_SESSION,
            'session_file' => $sessionFile,
            'session_file_exists' => is_file($sessionFile),
            'session_save_path' => $savePath,
            'note' => 'Revisar auth-verify.log y session-raw-<id>.txt en el servidor para más detalles.'
        ]
    ]);
    exit;
}

// No autenticado (respuesta por defecto)
http_response_code(401);
echo json_encode(['success' => false, 'message' => 'No autenticado']);
exit;
?>
