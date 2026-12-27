(function () {
    'use strict';

    const config = window.felcoreCheckout;
    const selector = '#billing_nit, #contact-felcore-fel-nit';
    let ultima;

    function identificacion(campo) {
        const valor = campo.value.toUpperCase().replace(/[\s-]/g, '');
        return valor === 'CF' || valor === 'C/F' ? '' : valor;
    }

    function mostrar(campo, texto) {
        let aviso = document.getElementById('felcore-nombre-sat');
        const contenedor = campo?.closest('.wc-block-components-text-input, #billing_nit_field, .form-row');
        if (!texto || !contenedor) {
            aviso?.remove();
            return;
        }
        if (!aviso) {
            aviso = document.createElement('p');
            aviso.id = 'felcore-nombre-sat';
            aviso.style.cssText = 'font-size: 0.875em; margin: 0;';
            aviso.setAttribute('role', 'status');
        }
        if (contenedor.nextElementSibling !== aviso) {
            contenedor.after(aviso);
        }
        aviso.textContent = texto;
    }

    document.addEventListener('input', evento => {
        if (evento.target.matches(selector)) {
            mostrar(evento.target, '');
        }
    });

    document.addEventListener('focusout', evento => {
        const campo = evento.target;
        if (!campo.matches(selector)) {
            return;
        }
        const nit = identificacion(campo);
        if (!nit) {
            mostrar(campo, '');
            return;
        }
        if (ultima?.nit === nit) {
            mostrar(campo, ultima.texto);
            return;
        }
        ultima = { nit, texto: config.consultando };
        mostrar(campo, ultima.texto);
        consultar(campo.id, ultima);
    });

    async function consultar(id, consulta) {
        const headers = { 'Content-Type': 'application/json' };
        if (config.nonce) {
            headers['X-WP-Nonce'] = config.nonce;
        }
        let texto = '';
        try {
            const respuesta = await fetch(config.url, {
                method: 'POST',
                credentials: 'same-origin',
                headers,
                body: JSON.stringify({ nit: consulta.nit })
            });
            if (respuesta.status !== 429 && respuesta.status !== 503) {
                const datos = await respuesta.json();
                texto = datos.nombre || datos.mensaje || '';
            }
        } catch (error) {
            // La consulta es informativa y no debe interrumpir la compra.
        }
        if (consulta !== ultima) {
            return;
        }
        consulta.texto = texto;
        // El checkout de bloques puede haber sustituido el campo durante la consulta.
        const campo = document.getElementById(id);
        mostrar(campo, campo && identificacion(campo) === consulta.nit ? texto : '');
    }
})();
