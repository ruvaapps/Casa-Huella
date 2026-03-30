<?php
@ini_set('display_errors','0');
error_reporting(0);
header('Content-Type: application/json; charset=utf-8');
// permitir pruebas desde herramientas (si usás CORS y distintos hosts)
header('Access-Control-Allow-Origin: *');
session_start();

// NUEVO/MEJORADO: escribir log en el mismo directorio que el script (__DIR__)
// Antes usaba __DIR__ . '/logs' -> ahora guardamos en __DIR__ (list-client-files.log)
if (!defined('CH_LOG_DIR')) {
    define('CH_LOG_DIR', __DIR__); // guardar logs en el mismo directorio que este archivo
}
$CH_LOG_FILE = CH_LOG_DIR . '/list-client-files.log';

// intentar crear/asegurar permiso del archivo de log en el mismo directorio
if (!is_file($CH_LOG_FILE)) {
    $created = @file_put_contents($CH_LOG_FILE, '['.date('c').'] Log creado: list-client-files.log' . PHP_EOL, FILE_APPEND | LOCK_EX);
    if ($created === false) {
        // si no se puede escribir en el directorio actual, dejar nota en PHP error_log y seguir sin interrumpir
        error_log('list-client-files.php: no se pudo crear ' . $CH_LOG_FILE . ' - ver permisos de escritura en ' . CH_LOG_DIR);
    } else {
        @chmod($CH_LOG_FILE, 0644);
    }
}

function lcf_log($msg) {
     $f = __DIR__ . '/list-client-files.log';
        $line = '['.date('c').'] '.$msg."\n";
        @file_put_contents($f, $line, FILE_APPEND | LOCK_EX);
}

// Entrada inicial: marcar inicio de ejecución y datos relevantes
lcf_log("=== START list-client-files.php === GET=" . json_encode($_GET) . " | COOKIE=" . json_encode($_COOKIE));

// Sanitiza nombre de carpeta (misma lógica usada en otros endpoints)
function sanitize_folder($s) {
    $s = strtolower(trim($s));
    $s = preg_replace('/[^a-z0-9@._-]+/', '', $s);
    $s = str_replace(['@', '.'], ['-', '-'], $s);
    $s = preg_replace('/-+/', '-', $s);
    $s = trim($s, '-');
    if ($s === '') return null;
    return $s;
}

// Obtener folder: primero desde sesión, luego desde GET
$folder = null;
if (!empty($_SESSION['user']['folder'])) {
    $folder = sanitize_folder($_SESSION['user']['folder']);
}
if (!$folder && isset($_GET['folder'])) {
    $folder = sanitize_folder($_GET['folder']);
}

lcf_log("Resolved folder: " . var_export($folder, true));

if (!$folder) {
    lcf_log("ERROR: Folder no especificado o inválido");
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Folder no especificado']);
    exit;
}

$base = __DIR__ . '/clients';
$userDir = $base . '/' . $folder;
$photosDir = $userDir . '/photos';
$reportsDir = $userDir . '/reports';

lcf_log([
    'paths' => [
        'base' => $base,
        'userDir' => $userDir,
        'photosDir' => $photosDir,
        'reportsDir' => $reportsDir
    ],
    'exists' => [
        'base' => is_dir($base),
        'userDir' => is_dir($userDir),
        'photosDir' => is_dir($photosDir),
        'reportsDir' => is_dir($reportsDir)
    ]
]);

$result = ['success' => true, 'folder' => $folder, 'photos' => [], 'reports' => []];

// Helper para devolver URL absoluta/relativa segura al archivo
function web_abs($relativePath) {
    // Devolver ruta relativa desde la raíz del sitio para evitar problemas de scheme/host
    // por ejemplo: "clients/folder/reports/file.txt" -> "/clients/folder/reports/file.txt"
    $p = str_replace('\\', '/', $relativePath);
    return '/' . ltrim($p, '/');
}

// Listar fotos
if (is_dir($photosDir)) {
    $files = @scandir($photosDir);
    if ($files === false) {
        lcf_log("WARN: scandir fallo en photosDir: " . $photosDir);
        $files = [];
    }
    foreach ($files as $f) {
        if ($f === '.' || $f === '..') continue;
        $full = $photosDir . '/' . $f;
        $isFile = is_file($full);
        $isReadable = is_readable($full);
        lcf_log("photo file: {$f} | is_file={$isFile} | is_readable={$isReadable}");
        if (!$isFile) continue;
        $rel = 'clients/' . $folder . '/photos/' . $f;
        $result['photos'][] = [
            'name' => $f,
            'url'  => web_abs($rel),
            'size' => filesize($full),
            'mtime'=> date('c', filemtime($full)),
            'accessible' => $isReadable
        ];
    }
} else {
    lcf_log("photosDir no existe: " . $photosDir);
}

// Listar reportes
if (is_dir($reportsDir)) {
    $files = @scandir($reportsDir);
    if ($files === false) {
        lcf_log("WARN: scandir fallo en reportsDir: " . $reportsDir);
        $files = [];
    }
    foreach ($files as $f) {
        if ($f === '.' || $f === '..') continue;
        $full = $reportsDir . '/' . $f;
        $isFile = is_file($full);
        $isReadable = is_readable($full);
        lcf_log("report file: {$f} | is_file={$isFile} | is_readable={$isReadable}");
        if (!$isFile) continue;
        // leer preview (primeros 1024 bytes)
        $preview = '';
        $handle = @fopen($full, 'r');
        if ($handle) {
            $preview = @fread($handle, 1024);
            fclose($handle);
            $preview = trim(preg_replace('/\s+/', ' ', strip_tags($preview)));
            lcf_log("report preview_len for {$f}: " . strlen($preview));
        } else {
            lcf_log("WARN: no se pudo abrir archivo para leer preview: " . $full);
        }
        $rel = 'clients/' . $folder . '/reports/' . $f;
        $result['reports'][] = [
            'name' => $f,
            'url'  => web_abs($rel),
            'size' => filesize($full),
            'mtime'=> date('c', filemtime($full)),
            'preview' => $preview,
            'accessible' => $isReadable
        ];
    }
} else {
    lcf_log("reportsDir no existe: " . $reportsDir);
}

// Ordenar por fecha descendente
usort($result['photos'], function($a,$b){ return strtotime($b['mtime']) - strtotime($a['mtime']); });
usort($result['reports'], function($a,$b){ return strtotime($b['mtime']) - strtotime($a['mtime']); });

// Añadir información de debug útil para el frontend (visible en autogestion.html #server-debug)
$result['debug'] = [
    'base' => $base,
    'userDir' => $userDir,
    'photosDir_exists' => is_dir($photosDir),
    'reportsDir_exists' => is_dir($reportsDir),
    'photos_count' => count($result['photos']),
    'reports_count' => count($result['reports']),
    'photos_sample' => array_map(function($p){ return ['name'=>$p['name'],'accessible'=>$p['accessible']]; }, array_slice($result['photos'],0,10)),
    'reports_sample' => array_map(function($r){ return ['name'=>$r['name'],'accessible'=>$r['accessible'],'preview_len'=>strlen($r['preview'] ?? '')]; }, array_slice($result['reports'],0,10))
];

// Log resumen final
lcf_log("SUMMARY: photos_count=" . $result['debug']['photos_count'] . " | reports_count=" . $result['debug']['reports_count']);
lcf_log("SAMPLES: " . json_encode(['photos_sample'=>$result['debug']['photos_sample'],'reports_sample'=>$result['debug']['reports_sample']], JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));

// Asegurar siempre campo success (compatibilidad con front)
if (!isset($result['success'])) $result['success'] = true;

echo json_encode($result);
exit;
?>
