<?php
// Minimal auth endpoint (demo). Replace with real DB-backed auth in production.
@ini_set('display_errors', '0');
error_reporting(0);
header('Content-Type: application/json; charset=utf-8');
session_start();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success'=>false,'message'=>'Método no permitido']);
    exit;
}

$rawEmail = isset($_POST['email']) ? trim($_POST['email']) : '';
$rawPass  = isset($_POST['password']) ? trim($_POST['password']) : '';

if (!$rawEmail || !$rawPass) {
    http_response_code(400);
    echo json_encode(['success'=>false,'message'=>'Faltan credenciales']);
    exit;
}

// DEMO: credenciales estáticas. En producción: consultar base de datos y usar password_verify().
$demoUsers = [
    // Cambiar/email y pass en producción. PASS demo: demo1234
    'cliente@ejemplo.com' => 'demo1234'
];

// simple check
if (isset($demoUsers[$rawEmail]) && hash_equals($demoUsers[$rawEmail], $rawPass)) {
    // login OK
    $_SESSION['user'] = ['email' => $rawEmail, 'login_at' => date('c')];
    echo json_encode(['success'=>true,'message'=>'Autenticado','user'=>$_SESSION['user']]);
    exit;
} else {
    http_response_code(401);
    echo json_encode(['success'=>false,'message'=>'Credenciales inválidas']);
    exit;
}

/*
NOTAS DE PRODUCCIÓN:
- No usar credenciales planas. Use una tabla de usuarios y password_hash()/password_verify().
- Forzar HTTPS, cookies seguras (session.cookie_secure), SameSite, tiempo de expiración.
- Implementar protección contra fuerza bruta (rate limit) y logging seguro.
*/
?>
<?php
@ini_set('display_errors', '0');
error_reporting(0);
header('Content-Type: application/json; charset=utf-8');
session_start();

if (isset($_SESSION['user']) && !empty($_SESSION['user']['email'])) {
    echo json_encode(['success'=>true,'user'=>['email'=>$_SESSION['user']['email']]]);
    exit;
} else {
    http_response_code(401);
    echo json_encode(['success'=>false,'message'=>'No autenticado']);
    exit;
}
?>
<?php
@ini_set('display_errors', '0');
error_reporting(0);
header('Content-Type: application/json; charset=utf-8');
session_start();

// destruir sesión
$_SESSION = [];
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}
session_destroy();

echo json_encode(['success'=>true,'message'=>'Sesión cerrada']);
exit;
?>

