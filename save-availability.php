<?php
// Simple endpoint para guardar availability.json de forma atómica.
// Asegurate de que el usuario tenga permisos de escritura en la carpeta del proyecto.
//
// Uso: POST JSON { booked: [...], available: [...] }
// GET: devuelve el contenido actual de availability.json (si existe)

header('Content-Type: application/json; charset=utf-8');

// permitir CORS si se necesita (opcional)
// header('Access-Control-Allow-Origin: *');

$method = $_SERVER['REQUEST_METHOD'];

$filename = __DIR__ . DIRECTORY_SEPARATOR . 'availability.json';

if ($method === 'GET') {
    if (!file_exists($filename)) {
        echo json_encode(['success' => true, 'booked' => [], 'available' => []]);
        exit;
    }
    $content = @file_get_contents($filename);
    if ($content === false) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'No se pudo leer el archivo de disponibilidad.']);
        exit;
    }
    // devolver tal cual el JSON almacenado (si es válido)
    $j = json_decode($content, true);
    if ($j === null) {
        // archivo corrupto -> devolver fallback
        echo json_encode(['success' => false, 'message' => 'Archivo inválido.', 'raw' => $content]);
        exit;
    }
    echo json_encode(array_merge(['success' => true], $j));
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método no soportado.']);
    exit;
}

// leer body
$raw = file_get_contents('php://input');
if (!$raw) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Sin contenido en la petición.']);
    exit;
}

$data = json_decode($raw, true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'JSON inválido.']);
    exit;
}

// validar estructura mínima
$booked = (isset($data['booked']) && is_array($data['booked'])) ? array_values($data['booked']) : [];
$available = (isset($data['available']) && is_array($data['available'])) ? array_values($data['available']) : [];

// normalizar (fechas tipo YYYY-MM-DD)
$normalize = function($arr){
    $out = [];
    foreach ($arr as $d) {
        $d = trim((string)$d);
        if ($d === '') continue;
        // simple validación YYYY-MM-DD
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) $out[] = $d;
    }
    return array_values(array_unique($out));
};

$booked = $normalize($booked);
$available = $normalize($available);

// evitar que una fecha esté en ambas listas
$available = array_values(array_diff($available, $booked));

$payload = ['booked' => $booked, 'available' => $available];

$json = json_encode($payload, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE);
if ($json === false) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Error codificando JSON.']);
    exit;
}

// escribir de forma atómica: temp + rename
$tmp = $filename . '.tmp';
if (@file_put_contents($tmp, $json) === false) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'No se pudo escribir archivo temporal.']);
    exit;
}
if (!@rename($tmp, $filename)) {
    // intento de fallback: copiar
    if (!@copy($tmp, $filename)) {
        @unlink($tmp);
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'No se pudo mover el archivo temporal. Compruebe permisos.']);
        exit;
    }
    @unlink($tmp);
}

echo json_encode(['success' => true, 'message' => 'Disponibilidad guardada en servidor.', 'booked_count' => count($booked), 'available_count' => count($available)]);
exit;

