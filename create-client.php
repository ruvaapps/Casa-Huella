<?php
@ini_set('display_errors', '0');
error_reporting(0);
header('Content-Type: application/json; charset=utf-8');

// Sólo POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success'=>false,'message'=>'Método no permitido']);
    exit;
}

// Leer email y contraseña opcional (soporta application/json y form-urlencoded)
$rawInput = file_get_contents('php://input');
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false && $rawInput) {
    $decoded = json_decode($rawInput, true);
    if (is_array($decoded)) {
        $email = isset($decoded['email']) ? trim($decoded['email']) : $email;
        $pass = isset($decoded['password']) ? (string)$decoded['password'] : $pass;
        $pass2 = isset($decoded['password2']) ? (string)$decoded['password2'] : $pass2;
    }
} else {
    // ya leido desde $_POST arriba en el archivo original, pero aseguramos variables si no lo estaban
    $email = isset($_POST['email']) ? trim($_POST['email']) : $email;
    $pass = isset($_POST['password']) ? (string)$_POST['password'] : $pass;
    $pass2 = isset($_POST['password2']) ? (string)$_POST['password2'] : $pass2;
}

// helper: convertir email en nombre de carpeta seguro (misma lógica que auth.php)
function email_to_folder($email) {
    $s = strtolower($email);
    $s = preg_replace('/[^a-z0-9@._-]+/', '', $s);
    $s = str_replace(['@', '.'], ['-', '-'], $s);
    $s = preg_replace('/-+/', '-', $s);
    $s = trim($s, '-');
    if ($s === '') $s = 'user-' . substr(md5($email), 0, 8);
    return $s;
}

// helpers para users.json con bloqueo atómico
function load_users_file($file) {
    if (!is_file($file) || !is_readable($file)) return [];
    $txt = @file_get_contents($file);
    $arr = @json_decode($txt, true);
    return is_array($arr) ? $arr : [];
}
function save_users_file($file, array $users) {
    $tmp = $file . '.tmp';
    $json = json_encode(array_values($users), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) return false;
    $ok = @file_put_contents($tmp, $json, LOCK_EX);
    if ($ok === false) return false;
    // rename atomic
    return @rename($tmp, $file);
}

$folder = email_to_folder($email);
$baseDir = __DIR__ . '/clients';
$userDir = $baseDir . DIRECTORY_SEPARATOR . $folder;

$created = false;
$errMsg = '';

if (!is_dir($baseDir)) {
    if (!@mkdir($baseDir, 0755, true)) {
        $errMsg = 'No se pudo crear el directorio base.';
    }
}

if ($errMsg === '') {
    if (!is_dir($userDir)) {
        if (!@mkdir($userDir, 0755, true)) {
            $errMsg = 'No se pudo crear la carpeta del cliente.';
        } else {
            // crear subcarpetas y un archivo placeholder
            @mkdir($userDir . DIRECTORY_SEPARATOR . 'photos', 0755, true);
            @mkdir($userDir . DIRECTORY_SEPARATOR . 'reports', 0755, true);
            @file_put_contents($userDir . DIRECTORY_SEPARATOR . 'README.txt', "Carpeta del cliente: {$email}\nCreada: " . date('c') . "\n");
            $created = true;
        }
    } else {
        // ya existe: considerarlo éxito y devolver folder
        $created = true;
    }
}

if ($created) {
    // Si se pasó contraseña, crear/actualizar usuario en users.json
    if ($pass && $pass2 && $pass === $pass2 && strlen($pass) >= 8) {
        $usersFile = __DIR__ . '/users.json';
        $users = load_users_file($usersFile);
        // Buscar si ya existe
        $idx = -1;
        foreach ($users as $i => $u) {
            if (!empty($u['email']) && strcasecmp($u['email'], $email) === 0) { $idx = $i; break; }
        }
        $folderName = $folder;
        $hashedPassword = password_hash($pass, PASSWORD_DEFAULT);
        if ($idx < 0) {
            $users[] = [
                'email' => $email,
                'password' => $hashedPassword,
                'role' => 'user',
                'folder' => $folderName,
                'created_at' => date('c'),
                'updated_at' => date('c')
            ];
        } else {
            $users[$idx]['password'] = $hashedPassword;
            $users[$idx]['updated_at'] = date('c');
            if (empty($users[$idx]['folder'])) $users[$idx]['folder'] = $folderName;
            if (empty($users[$idx]['role'])) $users[$idx]['role'] = 'user';
        }
        if (!save_users_file($usersFile, $users)) {
            @file_put_contents(__DIR__ . '/create-client.log', "[".date('c')."] Error guardando users.json para {$email}\n", FILE_APPEND | LOCK_EX);
            // Respondemos pero indicamos que usuario no pudo guardarse
            echo json_encode(['success'=>true, 'folder'=>$folder, 'path'=>'clients/' . $folder, 'warning'=>'No se pudo guardar users.json (revisar permisos)']);
            exit;
        }
    }

    echo json_encode(['success'=>true, 'folder'=>$folder, 'path'=>'clients/' . $folder]);
    exit;
} else {
    http_response_code(500);
    // log para admin
    @file_put_contents(__DIR__ . '/create-client.log', "[".date('c')."] Error creando cliente {$email}: {$errMsg}\n", FILE_APPEND | LOCK_EX);
    echo json_encode(['success'=>false,'message'=>$errMsg ?: 'Error desconocido']);
    exit;
}
?>
