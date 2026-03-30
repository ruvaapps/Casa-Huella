<?php
@ini_set('display_errors', '0');
error_reporting(0);
header('Content-Type: application/json; charset=utf-8');

// Sólo POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método no permitido']);
    exit;
}

// Helper: sanitizar folder (basado en email->folder)
function sanitize_folder($s) {
    $s = strtolower(trim($s));
    $s = preg_replace('/[^a-z0-9@._-]+/', '', $s);
    $s = str_replace(['@', '.'], ['-', '-'], $s);
    $s = preg_replace('/-+/', '-', $s);
    $s = trim($s, '-');
    if ($s === '') $s = 'user-' . substr(md5(uniqid('', true)), 0, 8);
    return $s;
}

// Helper: nombre seguro de archivo
function safe_filename($name) {
    $ext = pathinfo($name, PATHINFO_EXTENSION);
    $base = pathinfo($name, PATHINFO_FILENAME);
    $base = preg_replace('/[^a-zA-Z0-9_-]/', '-', $base);
    $base = substr($base, 0, 60);
    $timestamp = time();
    $extPart = $ext ? '.' . preg_replace('/[^a-zA-Z0-9]/','', $ext) : '';
    return $base . '-' . $timestamp . $extPart;
}

// Parámetros
$action = isset($_POST['action']) ? $_POST['action'] : '';
$folderRaw = isset($_POST['folder']) ? $_POST['folder'] : '';

if (!$folderRaw) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Falta parámetro folder']);
    exit;
}

$folder = sanitize_folder($folderRaw);
$base = __DIR__ . '/clients';
$userDir = $base . '/' . $folder;

// crear directorios base/usuario si hacen falta
if (!is_dir($userDir)) {
    if (!@mkdir($userDir, 0755, true)) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'No se pudo crear la carpeta del cliente']);
        exit;
    }
}

if ($action === 'photo') {
    // validar existencia de archivos
    if (empty($_FILES) || !isset($_FILES['files'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'No se recibieron archivos']);
        exit;
    }

    $saveDir = $userDir . '/photos';
    if (!is_dir($saveDir)) @mkdir($saveDir, 0755, true);

    $saved = [];
    $files = $_FILES['files'];
    $isArray = is_array($files['name']);
    $count = $isArray ? count($files['name']) : 1;

    // Limites y tipos permitidos (simple)
    $allowedMime = ['image/jpeg','image/png','image/webp','image/gif'];
    $maxFileSize = 5 * 1024 * 1024; // 5 MB por archivo

    $finfo = finfo_open(FILEINFO_MIME_TYPE);

    for ($i = 0; $i < $count; $i++) {
        if ($isArray) {
            $name = $files['name'][$i];
            $tmp  = $files['tmp_name'][$i];
            $err  = $files['error'][$i];
            $size = $files['size'][$i];
        } else {
            $name = $files['name'];
            $tmp  = $files['tmp_name'];
            $err  = $files['error'];
            $size = $files['size'];
        }

        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) continue;
        if ($size > $maxFileSize) continue;

        $mime = finfo_file($finfo, $tmp);
        if (!in_array($mime, $allowedMime)) continue;

        $targetName = safe_filename($name);
        $targetPath = $saveDir . '/' . $targetName;

        if (@move_uploaded_file($tmp, $targetPath)) {
            // ruta relativa para uso en frontend
            $saved[] = 'clients/' . $folder . '/photos/' . $targetName;
        }
    }
    finfo_close($finfo);

    if ($saved) {
        echo json_encode(['success' => true, 'saved' => $saved]);
        exit;
    } else {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'No se pudieron guardar los archivos o archivos no válidos (tipo/tamaño)']);
        exit;
    }

} elseif ($action === 'report') {
    $title = isset($_POST['title']) ? trim($_POST['title']) : '';
    $text  = isset($_POST['text']) ? trim($_POST['text']) : '';
    if ($title === '' && $text === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Título o texto requerido']);
        exit;
    }

    $saveDir = $userDir . '/reports';
    if (!is_dir($saveDir)) @mkdir($saveDir, 0755, true);

    $safeTitle = $title ? preg_replace('/[^a-zA-Z0-9_-]/', '-', substr($title,0,60)) : 'reporte';
    $filename = $safeTitle . '-' . time() . '.txt';
    $path = $saveDir . '/' . $filename;

    $content = "Título: " . $title . "\n\n";
    $content .= "Mensaje:\n" . $text . "\n\n";
    $content .= "Creado: " . date('c') . "\n";

    if (@file_put_contents($path, $content) !== false) {
        echo json_encode(['success' => true, 'file' => 'clients/' . $folder . '/reports/' . $filename]);
        exit;
    } else {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'No se pudo guardar el reporte']);
        exit;
    }

} elseif ($action === 'delete') {
    // Eliminar un archivo del servidor
    // Se espera 'path' (puede ser: 'clients/<folder>/photos/archivo.jpg' o '/clients/.../archivo' o URL completa)
    $path = isset($_POST['path']) ? trim((string)$_POST['path']) : '';
    if ($path === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Falta parámetro path']);
        exit;
    }

    // Si se pasó una URL, extraer la ruta
    $maybeUrlPath = parse_url($path, PHP_URL_PATH);
    if ($maybeUrlPath) $path = $maybeUrlPath;

    // Normalizar: quitar prefijos de slash
    $rel = ltrim($path, '/');

    // Evitar referencias fuera del proyecto: construir candidate absoluto
    $candidate = realpath(__DIR__ . '/' . $rel);
    $userReal = realpath($userDir);

    // Si el fichero no existe con realpath, quizás fue pasado relativo sin existir -> construir ruta prevista
    if ($candidate === false) {
        $candidate = __DIR__ . '/' . $rel;
    }

    // Seguridad: el archivo a eliminar debe residir dentro del directorio del cliente
    // Comprobar realpath del directorio padre del candidato
    $candidateDir = realpath(dirname($candidate));
    if ($candidateDir === false) {
        // Si no existe el directorio, no hay nada que borrar
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Archivo no encontrado']);
        exit;
    }
    // Normalizar separadores
    $candidateDirN = str_replace('\\', '/', $candidateDir);
    $userRealN = $userReal ? str_replace('\\', '/', $userReal) : null;

    if (!$userRealN || strpos($candidateDirN, $userRealN) !== 0) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Ruta inválida o fuera del directorio del cliente']);
        exit;
    }

    // Verificar fichero y permisos
    if (!is_file($candidate) || !is_readable($candidate)) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Archivo no encontrado o no legible']);
        exit;
    }

    // Intentar eliminar
    if (@unlink($candidate)) {
        echo json_encode(['success' => true, 'message' => 'Archivo eliminado']);
        exit;
    } else {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'No se pudo eliminar el archivo (permiso/IO)']);
        exit;
    }
} else {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Acción inválida']);
    exit;
}
?>

