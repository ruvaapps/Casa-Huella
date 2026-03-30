<?php
// Evitar que warnings rompan la salida JSON
@ini_set('display_errors', '0');
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);

header('Content-Type: application/json; charset=utf-8');

$logFile = __DIR__ . '/contact-send.log';
function write_log($msg) {
    global $logFile;
    $line = "[" . date('Y-m-d H:i:s') . "] " . $msg . PHP_EOL;
    @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // Health-check: indica que PHP se está ejecutando
    echo json_encode(['success' => true, 'message' => 'contact-send.php ejecutado (GET). PHP activo.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método no permitido']);
    exit;
}

// Sanitizar entradas
function clean_text($s) {
    $s = trim($s);
    $s = str_replace(["\r", "\n"], [' ', ' '], $s); // evitar inyección de cabeceras
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$name = isset($_POST['name']) ? clean_text($_POST['name']) : '';
$email = isset($_POST['email']) ? filter_var(trim($_POST['email']), FILTER_SANITIZE_EMAIL) : '';
$phone = isset($_POST['phone']) ? clean_text($_POST['phone']) : '';
$message = isset($_POST['message']) ? trim($_POST['message']) : '';

if (!$name || !$email) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Faltan datos requeridos (nombre o email).']);
    exit;
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Email inválido.']);
    exit;
}

// Preparar correo
$to = 'infocasayhuella@lovar.com.ar';
$subject = 'Reserva Entrevista - Casa&Huella';
$body  = "Nueva reserva de entrevista\n\n";
$body .= "Nombre: {$name}\n";
$body .= "Email: {$email}\n";
$body .= "Teléfono: {$phone}\n\n";
$body .= "Mensaje:\n" . trim($message) . "\n\n";
$body .= "Enviado desde el formulario de la web.";

// Cabeceras seguras
$from_address = 'no-reply@casahuella.lovar.com.ar';
$headers = [];
$headers[] = 'From: Casa & Huella <' . $from_address . '>';
$headers[] = 'Reply-To: ' . $email;
$headers[] = 'MIME-Version: 1.0';
$headers[] = 'Content-Type: text/plain; charset=UTF-8';

$sent = false;
try {
    $sent = @mail($to, $subject, $body, implode("\r\n", $headers));
} catch (Exception $e) {
    write_log('Mail exception: ' . $e->getMessage());
}

if ($sent) {
    echo json_encode(['success' => true, 'message' => 'Enviado correctamente.']);
    exit;
} else {
    // Registrar para debugging
    $remote = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'cli';
    $postSnapshot = json_encode(['name'=>$name,'email'=>$email,'phone'=>$phone,'message'=>$message]);
    write_log("Mail send failed. Remote: {$remote}. POST: {$postSnapshot}");
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'No se pudo enviar el correo desde el servidor. Revise el log: contact-send.log']);
    exit;
}
?>
