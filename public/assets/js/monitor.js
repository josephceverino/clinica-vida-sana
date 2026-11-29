(() => {
    'use strict';
    const panel = document.querySelector('[data-monitor]');
    if (!panel) return;

    const aviso = panel.querySelector('[data-monitor-estado]');
    const fecha = panel.querySelector('[data-monitor-fecha]');
    const respaldo = panel.querySelector('[data-monitor-respaldo]');
    const fechaLima = new Intl.DateTimeFormat('es-PE', {
        dateStyle: 'medium', timeStyle: 'medium', timeZone: 'America/Lima'
    });
    const numero = new Intl.NumberFormat('es-PE', { maximumFractionDigits: 1 });
    const textos = {
        activo: 'Activo', esperando: 'En espera', en_ejecucion: 'En ejecución',
        inactivo: 'Inactivo', fallido: 'Fallido', transicion: 'En transición',
        no_encontrado: 'Unidad ausente', no_disponible: 'No disponible',
        ok: 'Responde', sin_respuesta: 'Sin respuesta', rechazado: 'Rechazado',
        no_coincide: 'Registro inesperado o ausente', error: 'Error de comprobación'
    };
    let consulta;
    let detenida = false;
    let ultimaMuestra;

    function pintarAviso(texto) {
        if (aviso.textContent !== texto) aviso.textContent = texto;
    }

    function pintarRecurso(nombre, porcentaje, detalle = '') {
        const valor = panel.querySelector('[data-monitor-valor="' + nombre + '"]');
        const medidor = panel.querySelector('[data-monitor-medidor="' + nombre + '"]');
        valor.textContent = porcentaje === null ? 'No disponible' : numero.format(porcentaje) + ' %';
        medidor.hidden = porcentaje === null;
        if (porcentaje !== null) medidor.value = porcentaje;
        panel.querySelector('[data-monitor-detalle="' + nombre + '"]').textContent = detalle;
    }

    function pintarEstado(elemento, estado) {
        elemento.textContent = textos[estado] ?? textos.no_disponible;
        elemento.dataset.estado = estado ?? 'no_disponible';
    }

    function pintar(muestra) {
        pintarRecurso('cpu', muestra?.cpu ?? null);
        for (const nombre of ['ram', 'disco']) {
            const capacidad = muestra?.[nombre];
            if (capacidad) {
                const gib = bytes => numero.format(bytes / (1024 ** 3));
                pintarRecurso(nombre, capacidad.usado / capacidad.total * 100,
                    gib(capacidad.usado) + ' de ' + gib(capacidad.total) + ' GiB');
            } else {
                pintarRecurso(nombre, null);
            }
        }
        const segundos = muestra?.uptime;
        panel.querySelector('[data-monitor-valor="uptime"]').textContent = segundos == null
            ? 'No disponible'
            : Math.floor(segundos / 86400) + ' d · '
                + Math.floor(segundos % 86400 / 3600) + ' h · '
                + Math.floor(segundos % 3600 / 60) + ' min';

        for (const elemento of panel.querySelectorAll('[data-monitor-unidad]')) {
            pintarEstado(elemento, muestra?.servicios[elemento.dataset.monitorUnidad]);
        }
        for (const elemento of panel.querySelectorAll('[data-monitor-red]')) {
            pintarEstado(elemento, muestra?.red[elemento.dataset.monitorRed]);
        }

        respaldo.textContent = muestra?.respaldo
            ? 'Exitoso · ' + fechaLima.format(muestra.respaldo * 1000) : textos.no_disponible;
        if (muestra) {
            const momento = new Date(muestra.generado_en * 1000);
            fecha.dateTime = momento.toISOString();
            fecha.textContent = fechaLima.format(momento);
        } else {
            fecha.removeAttribute('datetime');
            fecha.textContent = '—';
        }
    }

    async function actualizar() {
        if (document.hidden || consulta || detenida) return;
        consulta = new AbortController();
        const controlador = consulta;
        const limite = setTimeout(() => controlador.abort(), 8000);
        try {
            const respuesta = await fetch(panel.dataset.monitor, {
                credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: controlador.signal
            });
            if (respuesta.status === 401 || respuesta.status === 403) {
                detenida = true;
                clearInterval(intervalo);
                ultimaMuestra = null;
                pintar(null);
                pintarAviso(respuesta.status === 401 ? 'La sesión terminó. Vuelve a iniciar sesión.'
                    : 'Tu cuenta ya no tiene acceso a las métricas.');
                return;
            }
            const datos = await respuesta.json();
            if (controlador.signal.aborted) throw controlador.signal.reason;
            if (!respuesta.ok) {
                ultimaMuestra = null;
                pintar(null);
                pintarAviso(datos.estado === 'no_disponible'
                    ? 'Métricas no disponibles en este entorno.' : 'No se pudo obtener una muestra válida.');
                return;
            }
            pintar(datos);
            ultimaMuestra = datos;
            const estado = datos.estado === 'desactualizado' ? 'Datos desactualizados' : 'Datos actualizados';
            pintarAviso(estado + (datos.parcial ? ' · Muestra parcial' : ''));
        } catch {
            pintar(ultimaMuestra);
            pintarAviso(ultimaMuestra ? 'Error de conexión · Última lectura sin vigencia confirmada'
                : 'Error de conexión · Métricas no disponibles');
        } finally {
            clearTimeout(limite);
            consulta = null;
        }
    }

    const intervalo = setInterval(actualizar, 15000);
    document.addEventListener('visibilitychange', actualizar);
    window.addEventListener('pagehide', () => {
        ultimaMuestra = null;
        consulta?.abort();
        pintar(null);
        if (!detenida) pintarAviso('Esperando una lectura…');
    });
    window.addEventListener('pageshow', evento => {
        if (evento.persisted) actualizar();
    });
    actualizar();
})();
