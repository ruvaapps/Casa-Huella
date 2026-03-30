<?php
// Lista clientes a partir de las carpetas en /clients
@ini_set('display_errors','0');
error_reporting(0);
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *'); // quitar/ajustar en producción
session_start();

$base = __DIR__ . '/clients';
$out = ['success' => true, 'clients' => []];

if (!is_dir($base)) {
    // devolver array vacío si no existe carpeta clients
    echo json_encode($out);
    exit;
}

$entries = @scandir($base);
if (!$entries) {
    echo json_encode($out);
    exit;
}

foreach ($entries as $name) {
    if ($name === '.' || $name === '..') continue;
    $full = $base . '/' . $name;
    if (!is_dir($full)) continue;

    // sanitizar nombre de carpeta (mantener letras, números, guiones, puntos y underscore)
    $folder = preg_replace('/[^a-z0-9._-]+/i', '', $name);
    if ($folder === '') continue;

    // intentar leer meta.json dentro de la carpeta para obtener email u otros metadatos
    $email = null;
    $metaFile = $full . '/meta.json';
    if (is_file($metaFile) && is_readable($metaFile)) {
        $txt = @file_get_contents($metaFile);
        if ($txt) {
            $m = @json_decode($txt, true);
            if (is_array($m) && !empty($m['email'])) {
                $email = trim((string)$m['email']);
            }
        }
    }

    // fallback: usar el nombre de carpeta como identificador (frontend puede usar folder si email no es real)
    if (!$email) $email = $folder;

    $out['clients'][] = [
        'folder' => $folder,
        'email'  => $email,
        'active' => true
    ];
}

// opcional: ordenar por folder
usort($out['clients'], function($a,$b){
    return strcasecmp($a['folder'], $b['folder']);
});

echo json_encode($out);
exit;
?>

