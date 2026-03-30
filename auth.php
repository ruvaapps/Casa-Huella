<?php
@ini_set('display_errors', '0');
error_reporting(0);
header('Content-Type: application/json; charset=utf-8');

// Añadir: asegurar modo estricto de sesiones para evitar fixation
@ini_set('session.use_strict_mode', '1');

// --- NUEVO: forzar directorio de sesiones local (misma carpeta del script) y loguear ---
$sessionsDir = __DIR__ . '/sessions';
if (!is_dir($sessionsDir)) @mkdir($sessionsDir, 0755, true);
if (is_dir($sessionsDir) && is_writable($sessionsDir)) {
    @session_save_path($sessionsDir);
} // no abortamos si no es escribible, seguirá usando el global
// Ajustar parámetros de cookie según esquema (HTTPS -> secure)
// REEMPLAZAR la obtención de 'domain' por la versión que elimina puerto
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
$lifetime = 0;
$host = $_SERVER['HTTP_HOST'] ?? '';
// quitar posible :port para que domain sea estable entre peticiones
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

// start session AFTER possibly setting session_save_path + cookie params
session_start();

// Añadir función de debug/log lo antes posible
function auth_debug_log($msg) {
    $f = __DIR__ . '/auth-debug.log';
    $line = '['.date('c').'] '.$msg."\n";
    @file_put_contents($f, $line, FILE_APPEND | LOCK_EX);
}

// Log inicial de diagnóstico de sesiones
auth_debug_log("SESSION HANDLER: " . ini_get('session.save_handler') . " | session_save_path: " . session_save_path() . " | target_sessions_dir: " . (isset($sessionsDir) ? $sessionsDir : '(none)'));

// helper: convertir email en nombre de carpeta seguro
function email_to_folder($email) {
    $s = strtolower(trim((string)$email));
    $s = preg_replace('/[^a-z0-9@._-]+/', '', $s);
    $s = str_replace(['@', '.'], ['-', '-'], $s);
    $s = preg_replace('/-+/', '-', $s);
    $s = trim($s, '-');
    if ($s === '') $s = 'user-' . substr(md5($email), 0, 8);
    return $s;
}

// helper: sanitize incoming folder-like strings (reuse)
function sanitize_folder($s) {
    $s = strtolower(trim((string)$s));
    $s = preg_replace('/[^a-z0-9._-]+/', '', $s);
    $s = str_replace(['@', '.'], ['-', '-'], $s);
    $s = preg_replace('/-+/', '-', $s);
    $s = trim($s, '-');
    return $s ?: null;
}

// CARGA/LECTURA usuarios: ahora detecta JSON inválido y lo loguea
function load_users($usersFile) {
    if (!is_file($usersFile) || !is_readable($usersFile)) return [];
    $txt = @file_get_contents($usersFile);
    if ($txt === false) {
        auth_debug_log("load_users: no se pudo leer users.json ({$usersFile})");
        return [];
    }
    // eliminar BOM si existe
    $txt = preg_replace('/^\x{FEFF}/u', '', $txt);
    $list = @json_decode($txt, true);
    if ($list === null && json_last_error() !== JSON_ERROR_NONE) {
        auth_debug_log("load_users: json_decode error: " . json_last_error_msg());
        // devolver null para que el caller pueda distinguir "archivo corrupto" de "sin usuarios"
        return null;
    }
    return is_array($list) ? $list : [];
}

// GUARDADO atómico de users.json
function save_users($usersFile, array $users) {
    $tmp = $usersFile . '.tmp';
    $json = json_encode(array_values($users), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        auth_debug_log("save_users: json_encode falló para users");
        return false;
    }
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        auth_debug_log("save_users: fallo al escribir temporal {$tmp}");
        return false;
    }
    if (!@rename($tmp, $usersFile)) {
        auth_debug_log("save_users: fallo al renombrar {$tmp} -> {$usersFile}");
        // intentar escritura directa como último recurso
        if (@file_put_contents($usersFile, $json, LOCK_EX) === false) {
            auth_debug_log("save_users: intento directo de file_put_contents falló para {$usersFile}");
            return false;
        }
    }
    return true;
}

function find_user_index(array $users, $email) {
    foreach ($users as $i => $u) {
        if (!empty($u['email']) && strcasecmp($u['email'], $email) === 0) return $i;
    }
    return -1;
}
function password_is_strong($pass) {
    return is_string($pass) && strlen($pass) >= 8;
}
function verify_password_legacy_or_hash($inputPass, $stored) {
    if ($stored === '') return false;
    if (strpos($stored, '$2y$') === 0 || strpos($stored, '$2a$') === 0 || strpos($stored, '$argon') === 0) {
        return password_verify($inputPass, $stored);
    }
    return hash_equals($stored, $inputPass);
}
function ensure_user_dirs($email, $folder) {
    $baseDir = __DIR__ . '/clients';
    if (!is_dir($baseDir)) @mkdir($baseDir, 0755, true);

    $userDir = $baseDir . '/' . $folder;
    $photosDir = $userDir . '/photos';
    $reportsDir = $userDir . '/reports';
    if (!is_dir($userDir)) @mkdir($userDir, 0755, true);
    if (!is_dir($photosDir)) @mkdir($photosDir, 0755, true);
    if (!is_dir($reportsDir)) @mkdir($reportsDir, 0755, true);

    $metaFile = $userDir . '/meta.json';
    if (!is_file($metaFile)) {
        $meta = ['email' => $email, 'created_at' => date('c')];
        @file_put_contents($metaFile, json_encode($meta, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
}

// Leer entrada (form-data o JSON)
$input = [];
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
if (stripos($contentType, 'application/json') !== false) {
    $raw = file_get_contents('php://input');
    $input = $raw ? json_decode($raw, true) : [];
} else {
    $input = $_POST;
}

$action = isset($input['action']) ? strtolower(trim((string)$input['action'])) : 'login';
$usersFile = __DIR__ . '/users.json';

// Antes de operar con usuarios, cargar y comprobar si el archivo está corrupto
$users = load_users($usersFile);
if ($users === null) {
    // users.json existe pero es inválido; logeamos y respondemos con error claro
    auth_debug_log("main: users.json corrupto o inválido - abortando autenticación");
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Error servidor: users.json corrupto. Revise el fichero en el servidor.']);
    exit;
}

// NUEVO: cambio de contraseña (autogestión)
if ($action === 'change_password') {
    $email = isset($input['email']) ? filter_var(trim($input['email']), FILTER_VALIDATE_EMAIL) : false;
    $current = isset($input['current_password']) ? (string)$input['current_password'] : '';
    $new = isset($input['new_password']) ? (string)$input['new_password'] : '';
    $confirm = isset($input['confirm_password']) ? (string)$input['confirm_password'] : '';

    if (!$email || $current === '' || $new === '' || $confirm === '') {
        auth_debug_log("change_password: Faltan campos email=$email");
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Faltan campos para cambiar contraseña']);
        exit;
    }
    if (!hash_equals($new, $confirm)) {
        auth_debug_log("change_password: confirmación no coincide para $email");
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'La confirmación no coincide']);
        exit;
    }
    if (!password_is_strong($new)) {
        auth_debug_log("change_password: contraseña débil para $email");
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'La nueva contraseña debe tener al menos 8 caracteres']);
        exit;
    }

    $idx = find_user_index($users, $email);
    if ($idx < 0) {
        auth_debug_log("change_password: usuario no encontrado $email");
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Usuario no encontrado']);
        exit;
    }
    $stored = isset($users[$idx]['password']) ? (string)$users[$idx]['password'] : '';
    if (!verify_password_legacy_or_hash($current, $stored)) {
        auth_debug_log("change_password: contraseña actual inválida para $email");
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Contraseña actual inválida']);
        exit;
    }

    $users[$idx]['password'] = password_hash($new, PASSWORD_DEFAULT);
    $users[$idx]['updated_at'] = date('c');
    if (!save_users($usersFile, $users)) {
        auth_debug_log("change_password: fallo al guardar users.json para $email");
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'No se pudo guardar la nueva contraseña']);
        exit;
    }

    echo json_encode(['success' => true, 'message' => 'Contraseña actualizada']);
    exit;
}

// NUEVO: reseteo por administrador (con sesión admin o credenciales admin)
if ($action === 'admin_set_password') {
    $targetEmail = isset($input['target_email']) ? filter_var(trim($input['target_email']), FILTER_VALIDATE_EMAIL) : false;
    $new = isset($input['new_password']) ? (string)$input['new_password'] : '';
    $confirm = isset($input['confirm_password']) ? (string)$input['confirm_password'] : '';
    $role = isset($input['role']) ? strtolower(trim((string)$input['role'])) : 'user';
    if (!in_array($role, ['user', 'admin'], true)) $role = 'user';

    if (!$targetEmail || $new === '' || $confirm === '') {
        auth_debug_log("admin_set_password: faltan campos target=$targetEmail");
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Faltan campos para reset de contraseña']);
        exit;
    }
    if (!hash_equals($new, $confirm)) {
        auth_debug_log("admin_set_password: confirmación no coincide para $targetEmail");
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'La confirmación no coincide']);
        exit;
    }
    if (!password_is_strong($new)) {
        auth_debug_log("admin_set_password: contraseña débil para $targetEmail");
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'La nueva contraseña debe tener al menos 8 caracteres']);
        exit;
    }

    $isAdminAuthorized = (isset($_SESSION['user']['role']) && $_SESSION['user']['role'] === 'admin');

    if (!$isAdminAuthorized) {
        $adminEmail = isset($input['admin_email']) ? filter_var(trim($input['admin_email']), FILTER_VALIDATE_EMAIL) : false;
        $adminPass = isset($input['admin_password']) ? (string)$input['admin_password'] : '';
        if (!$adminEmail || $adminPass === '') {
            auth_debug_log("admin_set_password: faltan credenciales admin");
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Se requiere sesión admin o credenciales admin']);
            exit;
        }
        $adminIdx = find_user_index($users, $adminEmail);
        if ($adminIdx < 0 || (($users[$adminIdx]['role'] ?? 'user') !== 'admin')) {
            auth_debug_log("admin_set_password: admin inválido $adminEmail");
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Administrador inválido']);
            exit;
        }
        $adminStored = isset($users[$adminIdx]['password']) ? (string)$users[$adminIdx]['password'] : '';
        if (!verify_password_legacy_or_hash($adminPass, $adminStored)) {
            auth_debug_log("admin_set_password: contraseña admin inválida $adminEmail");
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Credenciales admin inválidas']);
            exit;
        }
    }

    $idx = find_user_index($users, $targetEmail);
    $created = false;
    if ($idx < 0) {
        $folder = sanitize_folder(email_to_folder($targetEmail));
        $users[] = [
            'email' => $targetEmail,
            'password' => password_hash($new, PASSWORD_DEFAULT),
            'role' => $role,
            'folder' => $folder,
            'created_at' => date('c'),
            'updated_at' => date('c')
        ];
        ensure_user_dirs($targetEmail, $folder);
        $created = true;
    } else {
        $users[$idx]['password'] = password_hash($new, PASSWORD_DEFAULT);
        if (empty($users[$idx]['folder'])) $users[$idx]['folder'] = sanitize_folder(email_to_folder($targetEmail));
        if (empty($users[$idx]['role'])) $users[$idx]['role'] = 'user';
        $users[$idx]['updated_at'] = date('c');
        ensure_user_dirs($targetEmail, $users[$idx]['folder']);
    }

    if (!save_users($usersFile, $users)) {
        auth_debug_log("admin_set_password: fallo al guardar users.json para $targetEmail");
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'No se pudo guardar users.json']);
        exit;
    }

    echo json_encode(['success' => true, 'message' => $created ? 'Usuario creado y contraseña asignada' : 'Contraseña actualizada por administrador']);
    exit;
}

// LOGIN (default)
$email = isset($input['email']) ? filter_var(trim($input['email']), FILTER_VALIDATE_EMAIL) : false;
$pass  = isset($input['password']) ? (string) $input['password'] : '';
if (!$email || $pass === '') {
    auth_debug_log("login: faltan credenciales email=$email");
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Faltan credenciales (email/password)']);
    exit;
}

$authenticated = false;
$userMeta = null;
$needsSave = false;

// $users ya fue cargado arriba y validado (no null)
if (is_array($users) && count($users)) {
    $idx = find_user_index($users, $email);
    if ($idx >= 0) {
        $stored = isset($users[$idx]['password']) ? (string)$users[$idx]['password'] : '';
        if (verify_password_legacy_or_hash($pass, $stored)) {
            $authenticated = true;
            $userMeta = $users[$idx];
            // migración transparente de texto plano a hash
            if ($stored !== '' && strpos($stored, '$2y$') !== 0 && strpos($stored, '$2a$') !== 0 && strpos($stored, '$argon') !== 0) {
                $users[$idx]['password'] = password_hash($pass, PASSWORD_DEFAULT);
                $users[$idx]['updated_at'] = date('c');
                $needsSave = true;
            }
        } else {
            auth_debug_log("login: password incorrecto para $email");
        }
    } else {
        auth_debug_log("login: usuario no encontrado $email");
    }
}
if ($needsSave) save_users($usersFile, $users);

// DEMO fallback: permitir SOLO si no hay usuarios cargados
if (!$authenticated) {
    $hasRealUsers = is_array($users) && count($users) > 0;
    if (!$hasRealUsers) {
        $demoEmail = 'cliente@ejemplo.com';
        $demoPass  = 'demo1234';
        if (strcasecmp($email, $demoEmail) === 0 && hash_equals($demoPass, $pass)) {
            $authenticated = true;
            $userMeta = ['email' => $demoEmail, 'role' => 'user'];
        }
    }
}

if (!$authenticated) {
    auth_debug_log("login: autenticación fallida para $email");
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Credenciales inválidas']);
    exit;
}

$folder = sanitize_folder($userMeta['folder'] ?? email_to_folder($email));
ensure_user_dirs($email, $folder);

// FIX: no usar $userDir indefinida (ensure_user_dirs ya crea meta.json)

// Guardar en sesión (endurecer sesión)
session_regenerate_id(true);
$_SESSION['user'] = [
    'email' => $email,
    'folder' => $folder,
    'role' => isset($userMeta['role']) ? $userMeta['role'] : 'user',
    'login_at' => date('c')
];

// reemitir cookie normalizada
try {
    if (PHP_VERSION_ID >= 70300) {
        setcookie(session_name(), session_id(), [
            'expires' => 0,
            'path' => '/',
            'domain' => $domain,
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    } else {
        @setcookie(session_name(), session_id(), 0, '/', $domain, $isHttps, true);
    }
    auth_debug_log("SESSION COOKIE setcookie() ejecutado domain={$domain} secure=" . ($isHttps ? '1':'0'));
} catch (\Throwable $e) {
    auth_debug_log("SESSION COOKIE setcookie error: " . $e->getMessage());
}

// volcar contenido serializado para diagnóstico
$enc = @session_encode();
@file_put_contents(__DIR__ . '/session-raw-' . session_id() . '.txt', $enc, LOCK_EX);
auth_debug_log("SESSION_ENCODE_LEN=" . (is_string($enc) ? strlen($enc) : 0) . " id=" . session_id());

// forzar escritura inmediata del fichero de sesión
session_write_close();

// Comprobar fichero de sesión real en disk
$savePath = session_save_path() ?: sys_get_temp_dir();
$sessionFile = rtrim($savePath, "/\\") . DIRECTORY_SEPARATOR . 'sess_' . session_id();
$exists = is_file($sessionFile) ? 'yes' : 'no';
$size = $exists ? @filesize($sessionFile) : 0;
auth_debug_log("SESSION CREATED id=" . session_id() . " save_path=" . $savePath . " session_file=" . $sessionFile . " exists=" . $exists . " size=" . $size);
if ($exists && $size === 0) {
    auth_debug_log("ERROR: session file size is 0 after write. Check permissions and session.save_handler. session.save_path: " . $savePath);
}

// Respuesta
echo json_encode(['success' => true, 'message' => 'Autenticado', 'user' => $_SESSION['user']]);
exit;

