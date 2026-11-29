<?php
// Contrato de la muestra publicada por infra/monitor/recolectar.sh.

const MONITOR_ARCHIVO = '/var/lib/vida-sana-monitor/metricas.json';
const MONITOR_LIMITE_BYTES = 16384;
const MONITOR_MAX_EDAD = 45;
const MONITOR_UNIDADES = [
    'httpd.service', 'php-fpm.service', 'mariadb.service', 'named.service',
    'kea-dhcp4.service', 'smb.service', 'vsftpd.service', 'sshd.service',
    'webmin.service', 'firewalld.service', 'samba-horario.timer', 'respaldo-clinica.timer',
];
const MONITOR_PUERTOS = [53, 88, 389];

function monitor_leer(): array
{
    if (config('monitor_archivo', '') !== MONITOR_ARCHIVO || PHP_OS_FAMILY !== 'Linux') {
        return ['estado' => 'no_disponible'];
    }

    if (!is_file(MONITOR_ARCHIVO)) {
        return ['estado' => 'no_disponible'];
    }
    $archivo = @fopen(MONITOR_ARCHIVO, 'rb');
    if ($archivo === false) {
        return ['estado' => 'error'];
    }

    try {
        $metadatos = fstat($archivo);
        if ($metadatos === false || ($metadatos['mode'] & 0170000) !== 0100000
            || $metadatos['size'] > MONITOR_LIMITE_BYTES) {
            return ['estado' => 'error'];
        }
        $contenido = stream_get_contents($archivo, MONITOR_LIMITE_BYTES + 1);
        return monitor_validar($contenido, time());
    } finally {
        fclose($archivo);
    }
}

function monitor_validar(string|false $contenido, int $ahora): array
{
    $error = ['estado' => 'error'];
    if ($contenido === false || strlen($contenido) > MONITOR_LIMITE_BYTES) {
        return $error;
    }

    try {
        $datos = json_decode($contenido, true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return $error;
    }
    if (!is_array($datos) || ($datos['version'] ?? null) !== 1
        || !is_int($datos['generado_en'] ?? null)
        || $datos['generado_en'] <= 0 || $datos['generado_en'] > $ahora + 5) {
        return $error;
    }

    $cpu = $datos['cpu'] ?? null;
    $uptime = $datos['uptime'] ?? null;
    $ram = $datos['ram'] ?? null;
    $disco = $datos['disco'] ?? null;
    $respaldo = $datos['respaldo'] ?? null;
    foreach (['cpu', 'uptime', 'ram', 'disco', 'respaldo'] as $clave) {
        if (!array_key_exists($clave, $datos)) {
            return $error;
        }
    }
    if (($cpu !== null && ((!is_int($cpu) && !is_float($cpu)) || $cpu < 0 || $cpu > 100))
        || ($uptime !== null && (!is_int($uptime) || $uptime < 0))
        || ($ram !== null && !monitor_capacidad_valida($ram))
        || ($disco !== null && !monitor_capacidad_valida($disco))
        || ($respaldo !== null && (!is_int($respaldo) || $respaldo <= 0 || $respaldo > $datos['generado_en']))) {
        return $error;
    }

    $servicios = [];
    foreach (MONITOR_UNIDADES as $unidad) {
        $estado = $datos['servicios'][$unidad] ?? null;
        if (!in_array($estado, ['activo', 'esperando', 'en_ejecucion', 'inactivo', 'fallido',
            'transicion', 'no_encontrado', 'no_disponible'], true)) {
            return $error;
        }
        $servicios[$unidad] = $estado;
    }

    $red = [];
    foreach (['icmp', 'dns', ...MONITOR_PUERTOS] as $prueba) {
        $estado = $datos['red'][$prueba] ?? null;
        if (!in_array($estado, ['ok', 'sin_respuesta', 'rechazado', 'no_coincide', 'error', 'no_disponible'], true)) {
            return $error;
        }
        $red[$prueba] = $estado;
    }

    $parcial = in_array(null, [$cpu, $ram, $disco, $uptime, $respaldo], true)
        || in_array('no_disponible', $servicios, true)
        || in_array('no_disponible', $red, true)
        || in_array('error', $red, true);

    return [
        'estado' => $ahora - $datos['generado_en'] > MONITOR_MAX_EDAD ? 'desactualizado' : 'actual',
        'parcial' => $parcial,
        'generado_en' => $datos['generado_en'],
        'cpu' => $cpu,
        'ram' => $ram === null ? null : ['total' => $ram['total'], 'usado' => $ram['usado']],
        'disco' => $disco === null ? null : ['total' => $disco['total'], 'usado' => $disco['usado']],
        'uptime' => $uptime,
        'servicios' => $servicios,
        'red' => $red,
        'respaldo' => $respaldo,
    ];
}

function monitor_capacidad_valida(mixed $capacidad): bool
{
    return is_array($capacidad)
        && is_int($capacidad['total'] ?? null) && $capacidad['total'] > 0
        && is_int($capacidad['usado'] ?? null)
        && $capacidad['usado'] >= 0 && $capacidad['usado'] <= $capacidad['total'];
}
