(function () {
    'use strict';

    const config = window.felcoreCheckout;
    const selector = '#billing_nit, #contact-felcore-fel-nit';
    const consultados = new Set();
    const nombres = new Map();
    for (const [nit, nombre] of config.consultados) {
        consultados.add(nit);
        if (nombre) {
            nombres.set(nit, nombre);
        }
    }
    let pendiente = '';
    let actual = '';

    const fila = document.createElement('div');
    fila.style.cssText = 'display: flex; align-items: center; gap: 0.75em; margin-top: 0.5em;';
    const boton = document.createElement('button');
    boton.type = 'button';
    boton.textContent = config.consultar;
    const aviso = document.createElement('p');
    aviso.id = 'felcore-nombre-sat';
    aviso.style.cssText = 'font-size: 0.875em; margin: 0; overflow-wrap: anywhere;';
    aviso.setAttribute('role', 'status');
    fila.append(boton, aviso);

    function identificacion(campo) {
        const valor = campo.value.toUpperCase().replace(/[\s-]/g, '');
        return valor === 'CF' || valor === 'C/F' ? '' : valor;
    }

    function actualizar() {
        const campo = document.querySelector(selector);
        const contenedor = campo?.closest('.wc-block-components-text-input, #billing_nit_field, .form-row');
        if (!contenedor) {
            fila.remove();
            return;
        }
        if (contenedor.nextElementSibling !== fila) {
            const clasico = campo.id === 'billing_nit';
            boton.className = clasico ? 'button' : 'wc-block-components-button';
            boton.style.cssText = clasico ? '' : 'font: inherit; font-size: 0.875em; padding: 0.5em 1em; background: transparent; color: inherit; border: 1px solid currentColor;';
            contenedor.after(fila);
        }
        const nit = identificacion(campo);
        boton.disabled = !nit || !!pendiente;
        if (nit !== actual) {
            actual = nit;
            aviso.textContent = nit && nit === pendiente ? config.consultando : nombres.get(nit) || (nit && !consultados.has(nit) ? config.sin_consultar : '');
        }
    }

    // Ambos checkouts pueden sustituir el campo. Reubicar la misma fila fuera del control.
    new MutationObserver(actualizar).observe(document.body, { childList: true, subtree: true });
    document.addEventListener('input', evento => {
        if (evento.target.matches(selector)) {
            actualizar();
        }
    });
    actualizar();

    boton.addEventListener('click', async () => {
        actualizar();
        const nit = actual;
        if (!nit || pendiente || nombres.has(nit)) {
            return;
        }
        pendiente = nit;
        boton.disabled = true;
        aviso.textContent = config.consultando;
        const headers = { 'Content-Type': 'application/json' };
        if (config.nonce) {
            headers['X-WP-Nonce'] = config.nonce;
        }
        let texto = config.error;
        try {
            const respuesta = await fetch(config.url, {
                method: 'POST',
                credentials: 'same-origin',
                headers,
                body: JSON.stringify({ nit })
            });
            if (respuesta.status !== 403 && respuesta.status !== 422) {
                consultados.add(nit);
            }
            if (respuesta.status !== 429 && respuesta.status !== 503) {
                const datos = await respuesta.json();
                if (respuesta.ok && datos.nombre) {
                    nombres.set(nit, datos.nombre);
                }
                texto = datos.nombre || datos.mensaje || texto;
            }
        } catch (error) {
            // La tienda no recibió la consulta: si no se repite, el pedido queda sin FEL.
            texto = config.reintentar;
        }
        pendiente = '';
        actualizar();
        if (actual === nit) {
            aviso.textContent = texto;
        }
    });
})();
