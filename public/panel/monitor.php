<?php
require_once __DIR__ . '/../../app/core/auth.php';
require_once __DIR__ . '/../../app/core/monitor.php';

header('Cache-Control: no-store');
requerir_rol(['admin']);

$titulo_pagina = 'Vida Sana Monitor';
$pagina_activa = 'monitor.php';
require __DIR__ . '/../../app/layout/panel_header.php';
?>

<div class="monitor" data-monitor="<?= e(url('/panel/monitor-metricas.php')) ?>">
    <header class="monitor-cabecera">
        <div>
            <h1>Vida Sana Monitor</h1>
            <p>Infraestructura de Clínica Vida Sana · Fedora y Windows Server</p>
        </div>
        <div class="monitor-actualizacion">
            <p data-monitor-estado role="status">Esperando la primera lectura…</p>
            <p>Última actualización: <time data-monitor-fecha>—</time></p>
        </div>
    </header>
    <noscript>Activa JavaScript para consultar las métricas de infraestructura.</noscript>

    <section class="monitor-recursos" aria-label="Recursos de Fedora">
        <?php foreach (['cpu' => 'CPU', 'ram' => 'Memoria RAM', 'disco' => 'Almacenamiento raíz',
            'uptime' => 'Tiempo de actividad'] as $clave => $texto): ?>
            <article class="monitor-tarjeta">
                <h2><?= e($texto) ?></h2>
                <p class="monitor-valor" data-monitor-valor="<?= e($clave) ?>">—</p>
                <?php if ($clave !== 'uptime'): ?>
                    <meter max="100" low="70" high="90" optimum="0"
                           aria-label="<?= e('Utilización de ' . $texto) ?>"
                           data-monitor-medidor="<?= e($clave) ?>" hidden></meter>
                    <p class="monitor-detalle" data-monitor-detalle="<?= e($clave) ?>"></p>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </section>

    <div class="monitor-secciones">
        <section class="monitor-tarjeta" aria-labelledby="monitor-unidades">
            <h2 id="monitor-unidades">Unidades de Fedora</h2>
            <?php foreach (['.service' => 'Servicios', '.timer' => 'Temporizadores'] as $sufijo => $grupo): ?>
                <h3><?= e($grupo) ?></h3>
                <dl class="monitor-lista">
                    <?php foreach (MONITOR_UNIDADES as $unidad): ?>
                        <?php if (str_ends_with($unidad, $sufijo)): ?>
                            <div>
                                <dt><?= e(substr($unidad, 0, -strlen($sufijo))) ?></dt>
                                <dd data-monitor-unidad="<?= e($unidad) ?>">—</dd>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </dl>
            <?php endforeach; ?>
        </section>

        <div class="monitor-secundarias">
            <section class="monitor-tarjeta" aria-labelledby="monitor-ad">
                <h2 id="monitor-ad">Windows Server y Active Directory</h2>
                <dl class="monitor-lista">
                    <?php foreach (['icmp' => 'Conectividad ICMP', 'dns' => 'Registro DNS SRV de AD',
                        53 => 'DNS · TCP 53', 88 => 'Kerberos · TCP 88', 389 => 'LDAP · TCP 389'] as $clave => $texto): ?>
                        <div>
                            <dt><?= e($texto) ?></dt>
                            <dd data-monitor-red="<?= e($clave) ?>">—</dd>
                        </div>
                    <?php endforeach; ?>
                    <div><dt>Autenticación en AD</dt><dd>No comprobada</dd></div>
                </dl>
            </section>

            <section class="monitor-tarjeta" aria-labelledby="monitor-respaldo">
                <h2 id="monitor-respaldo">Último respaldo exitoso</h2>
                <p data-monitor-respaldo>—</p>
                <p class="monitor-detalle">La fecha se publica cuando la tarea de respaldo confirma el resultado.</p>
            </section>
        </div>
    </div>
</div>
<script src="<?= e(recurso('/assets/js/monitor.js')) ?>" defer></script>

<?php require __DIR__ . '/../../app/layout/panel_footer.php'; ?>
