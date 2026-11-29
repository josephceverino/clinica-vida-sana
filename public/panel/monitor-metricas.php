<?php
require_once __DIR__ . '/../../app/core/auth.php';
require_once __DIR__ . '/../../app/core/monitor.php';

ini_set('display_errors', '0');
// Limita la espera de mysqlnd durante el sondeo sin cambiar las demás rutas.
ini_set('mysqlnd.net_read_timeout', '4');
enviar_cabeceras_seguridad();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function monitor_responder(int $codigo, array $respuesta): never
{
    http_response_code($codigo);
    echo json_encode($respuesta, JSON_THROW_ON_ERROR);
    exit;
}

try {
    if (!validar_sesion_actual(true)) {
        monitor_responder(401, ['estado' => 'sesion_requerida']);
    }
    $rol = usuario_actual()['rol'];
    session_write_close();
    if ($rol !== 'admin') {
        monitor_responder(403, ['estado' => 'acceso_denegado']);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET');
        monitor_responder(405, ['estado' => 'metodo_no_permitido']);
    }

    $muestra = monitor_leer();
    $valida = in_array($muestra['estado'], ['actual', 'desactualizado'], true);
    monitor_responder($valida ? 200 : 503, $muestra);
} catch (Throwable $error) {
    error_log('Vida Sana Monitor: fallo al autorizar o entregar la muestra (' . get_class($error) . ').');
    monitor_responder(503, ['estado' => 'error']);
}
