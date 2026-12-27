(function () {
    'use strict';

    const pos = document.getElementById('felcore-pos');
    if (!pos) {
        return;
    }

    const config = window.felcorePos;
    const { __, sprintf } = wp.i18n;
    const formato = new Intl.NumberFormat('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const dinero = centavos => 'Q' + formato.format(centavos / 100);
    const sinRespuesta = __('No se recibió una respuesta válida del servidor.', 'felcore-fel');

    function elemento(tipo, clase, texto) {
        const nodo = document.createElement(tipo);
        if (clase) {
            nodo.className = 'fcpos-' + clase;
        }
        if (texto !== undefined) {
            nodo.textContent = texto;
        }
        return nodo;
    }

    function boton(texto, accion, clase) {
        const nodo = elemento('button', clase, texto);
        nodo.type = 'button';
        nodo.addEventListener('click', accion);
        return nodo;
    }

    function enlace(texto, url) {
        const nodo = elemento('a', '', texto);
        nodo.href = url;
        return nodo;
    }

    function campo(texto, control) {
        const etiqueta = elemento('label', 'campo', texto);
        etiqueta.append(control);
        return etiqueta;
    }

    function opcion(valor, texto) {
        const nodo = elemento('option', '', texto);
        nodo.value = valor;
        return nodo;
    }

    function mensaje(clase) {
        const nodo = elemento('div', clase);
        nodo.setAttribute('aria-live', 'polite');
        return nodo;
    }

    async function renovarNonce() {
        let nonce;
        try {
            const respuesta = await fetch(config.renovar, { mode: 'same-origin', credentials: 'same-origin' });
            nonce = respuesta.ok ? (await respuesta.text()).trim() : '';
        } catch (error) {
            nonce = '';
        }
        if (!nonce || nonce === '0') {
            const error = new Error(__('Su sesión terminó. Recargue la página e inicie sesión.', 'felcore-fel'));
            error.status = 403;
            throw error;
        }
        config.nonce = nonce;
    }

    async function api(ruta, parametros = {}, datos, renovar = true) {
        const url = new URL(config.api);
        if (url.searchParams.has('rest_route')) {
            url.searchParams.set('rest_route', url.searchParams.get('rest_route') + ruta);
        } else {
            url.pathname += ruta;
        }
        for (const [clave, valor] of Object.entries(parametros)) {
            url.searchParams.set(clave, valor);
        }
        const opciones = { headers: { 'X-WP-Nonce': config.nonce } };
        if (datos) {
            opciones.method = 'POST';
            opciones.headers['Content-Type'] = 'application/json';
            opciones.body = JSON.stringify(datos);
        }
        let respuesta, resultado;
        try {
            respuesta = await fetch(url, opciones);
            resultado = await respuesta.json();
        } catch (error) {
            const fallo = new Error(sinRespuesta);
            if (respuesta && !respuesta.ok) {
                fallo.status = respuesta.status;
            }
            throw fallo;
        }
        if (renovar && respuesta.status === 403 && resultado?.code === 'rest_cookie_invalid_nonce') {
            await renovarNonce();
            return api(ruta, parametros, datos, false);
        }
        if (!respuesta.ok) {
            const error = new Error(resultado?.message || sinRespuesta);
            error.status = respuesta.status;
            throw error;
        }
        return resultado;
    }

    function uuid() {
        if (crypto.randomUUID) {
            return crypto.randomUUID();
        }
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 15) | 64;
        bytes[8] = (bytes[8] & 63) | 128;
        return Array.from(bytes, (n, i) =>
            ([4, 6, 8, 10].includes(i) ? '-' : '') + n.toString(16).padStart(2, '0')
        ).join('');
    }

    const cabecera = elemento('header', 'cabecera');
    cabecera.append(
        elemento('h1', '', config.tienda),
        boton(__('Últimas ventas', 'felcore-fel'), ultimasVentas),
        enlace(__('Salir', 'felcore-fel'), config.salir)
    );
    pos.append(cabecera);
    if (config.sandbox) {
        pos.append(elemento('div', 'aviso', __('Modo de prueba: las facturas no llegan a la SAT', 'felcore-fel')));
    }
    if (!config.activa) {
        const aviso = elemento('div', 'aviso', __('La facturación FEL no está activa: las ventas se guardan sin factura', 'felcore-fel'));
        aviso.append(' ', enlace(__('Ajustes FEL', 'felcore-fel'), config.ajustes));
        pos.append(aviso);
    }
    const errorMoneda = __('Para cobrar, configure la moneda de la tienda en quetzales (GTQ).', 'felcore-fel');
    if (!config.moneda_ok) {
        pos.append(elemento('div', 'aviso', errorMoneda));
    }

    const caja = elemento('div', 'caja');
    const catalogo = elemento('section', 'catalogo');
    const carrito = elemento('section', 'carrito');
    const resultado = elemento('section', 'resultado');
    caja.append(catalogo, carrito);
    pos.append(caja, resultado);
    document.body.append(pos);
    document.body.classList.add('fcpos-abierto');
    const administrador = document.getElementById('wpwrap');
    if (administrador) {
        administrador.inert = true;
    }

    const buscar = elemento('input');
    buscar.type = 'search';
    buscar.autocomplete = 'off';
    const categoria = elemento('select');
    categoria.append(opcion('', __('Todas', 'felcore-fel')));
    for (const item of config.categorias) {
        categoria.append(opcion(item.id, item.nombre));
    }
    const filtros = elemento('div', 'filtros');
    filtros.append(
        campo(__('Buscar por nombre, SKU o código de barras', 'felcore-fel'), buscar),
        campo(__('Categoría', 'felcore-fel'), categoria)
    );
    const lista = elemento('div', 'lista');
    const productos = elemento('div', 'productos');
    const info = mensaje('info');
    const mas = boton(__('Cargar más', 'felcore-fel'), () => cargar(pagina + 1), 'mas');
    lista.append(productos, info, mas);
    catalogo.append(filtros, lista);

    let pagina = 0;
    let busqueda = 0;
    let demora;

    function producto(p) {
        const ficha = boton('', () => agregar(p), 'producto');
        ficha.disabled = p.agotado || (p.existencias !== null && p.existencias < 1);
        if (p.imagen) {
            const imagen = elemento('img');
            imagen.alt = '';
            imagen.loading = 'lazy';
            imagen.src = p.imagen;
            ficha.append(imagen);
        }
        ficha.append(elemento('span', 'nombre', p.nombre), elemento('strong', 'precio', dinero(p.precio)));
        let stock = __('Disponible', 'felcore-fel');
        if (ficha.disabled) {
            stock = __('Agotado', 'felcore-fel');
        } else if (p.existencias !== null) {
            /* translators: %s: unidades disponibles. */
            stock = sprintf(__('Existencias: %s', 'felcore-fel'), p.existencias);
        }
        ficha.append(elemento('span', 'stock', stock));
        return ficha;
    }

    function filtrar() {
        clearTimeout(demora);
        busqueda++;
        mas.hidden = true;
        demora = setTimeout(() => cargar(), 250);
    }

    async function cargar(numero = 1, lector = false) {
        clearTimeout(demora);
        const turno = ++busqueda;
        const texto = buscar.value.trim();
        mas.hidden = true;
        info.textContent = __('Cargando productos…', 'felcore-fel');
        if (numero === 1) {
            productos.replaceChildren();
            lista.scrollTop = 0;
        }
        try {
            const datos = await api('productos', { buscar: texto, categoria: categoria.value, pagina: numero });
            if (turno !== busqueda) {
                return;
            }
            pagina = numero;
            productos.append(...datos.productos.map(producto));
            if (lector && texto) {
                const coincide = valor => valor && String(valor).toUpperCase() === texto.toUpperCase();
                const encontrado = datos.productos.find(p => coincide(p.codigo) || coincide(p.sku));
                if (!encontrado && datos.hay_mas) {
                    cargar(numero + 1, true);
                    return;
                }
                if (encontrado) {
                    agregar(encontrado);
                    buscar.value = '';
                    buscar.focus();
                    cargar();
                    return;
                }
            }
            mas.hidden = !datos.hay_mas;
            info.textContent = productos.childElementCount ? '' : __('No se encontraron productos.', 'felcore-fel');
        } catch (error) {
            if (turno === busqueda) {
                info.replaceChildren(error.message, ' ', boton(__('Reintentar', 'felcore-fel'), () => cargar(numero, lector)));
            }
        }
    }

    buscar.addEventListener('input', filtrar);
    buscar.addEventListener('keydown', evento => {
        if (evento.key === 'Enter') {
            evento.preventDefault();
            cargar(1, true);
        }
    });
    categoria.addEventListener('change', () => cargar());

    const lineas = new Map();
    const detalle = elemento('div', 'detalle');
    const vacio = elemento('p', 'vacio', __('Agregue productos al carrito para cobrar.', 'felcore-fel'));
    detalle.append(vacio);
    const avisoStock = mensaje('error');
    const nit = elemento('input');
    nit.maxLength = 20;
    nit.placeholder = __('Consumidor final (CF)', 'felcore-fel');
    nit.autocomplete = 'off';
    const consultarNit = boton(__('Consultar', 'felcore-fel'), consultar);
    const filaNit = elemento('div', 'nit');
    filaNit.append(campo(__('NIT o CUI', 'felcore-fel'), nit), consultarNit);
    const receptor = mensaje('receptor');
    const total = mensaje('total');
    const pago = elemento('select');
    pago.append(
        opcion('efectivo', __('Efectivo', 'felcore-fel')),
        opcion('tarjeta', __('Tarjeta', 'felcore-fel')),
        opcion('transferencia', __('Transferencia', 'felcore-fel'))
    );
    const recibido = elemento('input');
    recibido.inputMode = 'decimal';
    recibido.autocomplete = 'off';
    const efectivo = campo(__('Recibido (Q)', 'felcore-fel'), recibido);
    const vuelto = mensaje('vuelto');
    const pagos = elemento('div', 'pagos');
    pagos.append(campo(__('Forma de pago', 'felcore-fel'), pago), efectivo);
    const campos = elemento('div', 'campos');
    campos.append(filaNit, receptor, total, pagos, vuelto);
    const motivo = mensaje('error');
    const estado = mensaje('estado');
    const cobrar = boton('', guardar, 'principal');
    const pie = elemento('div', 'pie');
    pie.append(campos, motivo, estado, cobrar);
    carrito.append(elemento('h2', '', __('Carrito', 'felcore-fel')), detalle, avisoStock, pie);

    let venta;
    let guardando = false;
    const nombres = new Map();
    let consultando = '';

    function identificacion() {
        const valor = nit.value.toUpperCase().replace(/[\s-]/g, '');
        return valor === 'CF' || valor === 'C/F' ? '' : valor;
    }

    async function consultar() {
        const valor = identificacion();
        if (!valor || consultando || nombres.has(valor)) {
            return;
        }
        consultando = valor;
        consultarNit.disabled = true;
        receptor.textContent = __('Consultando…', 'felcore-fel');
        const actual = venta;
        let nombre, errorConsulta;
        try {
            nombre = (await api('receptor', { nit: valor })).nombre;
        } catch (error) {
            errorConsulta = error.message + ' ' + __('Puede continuar con la venta.', 'felcore-fel');
        }
        if (actual !== venta) {
            return;
        }
        consultando = '';
        consultarNit.disabled = !identificacion();
        if (nombre) {
            nombres.set(valor, nombre);
        }
        if (identificacion() === valor) {
            receptor.textContent = nombre || errorConsulta || sinRespuesta;
        }
    }

    nit.addEventListener('keydown', evento => {
        if (evento.key === 'Enter') {
            evento.preventDefault();
            consultarNit.click();
        }
    });
    nit.addEventListener('input', () => {
        const valor = identificacion();
        receptor.textContent = valor && valor === consultando ? __('Consultando…', 'felcore-fel') : nombres.get(valor) || '';
        actualizar();
    });
    pago.addEventListener('change', actualizar);
    recibido.addEventListener('input', actualizar);

    function agregar(p) {
        if (guardando || caja.hidden) {
            return false;
        }
        const anterior = lineas.get(p.id);
        const cantidad = anterior ? anterior.cantidad + 1 : 1;
        if (p.agotado || (p.existencias !== null && cantidad > p.existencias)) {
            avisoStock.textContent = p.nombre + ' · ' + __('No hay más existencias.', 'felcore-fel');
            return false;
        }
        if (anterior) {
            anterior.cambiar(cantidad);
            return true;
        }

        const fila = elemento('div', 'linea');
        const unidades = elemento('input');
        unidades.type = 'number';
        unidades.min = 1;
        unidades.inputMode = 'numeric';
        if (p.existencias !== null) {
            unidades.max = p.existencias;
        }
        const importe = elemento('strong');
        const menos = boton('−', () => cambiar(linea.cantidad - 1));
        const masUno = boton('+', () => cambiar(linea.cantidad + 1));
        menos.setAttribute('aria-label', __('Restar una unidad', 'felcore-fel') + ' · ' + p.nombre);
        masUno.setAttribute('aria-label', __('Sumar una unidad', 'felcore-fel') + ' · ' + p.nombre);
        const cantidadProducto = elemento('label');
        cantidadProducto.append(elemento('span', 'solo-lector', __('Cantidad', 'felcore-fel') + ' · ' + p.nombre), unidades);
        const quitar = boton(__('Quitar', 'felcore-fel'), () => {
            lineas.delete(p.id);
            fila.remove();
            actualizar();
        }, 'quitar');
        const linea = { id: p.id, nombre: p.nombre, precio: p.precio, cantidad, cambiar };
        function cambiar(valor) {
            linea.cantidad = Math.max(1, Math.min(Math.floor(valor), p.existencias ?? Number.MAX_SAFE_INTEGER));
            unidades.value = linea.cantidad;
            menos.disabled = linea.cantidad === 1;
            masUno.disabled = linea.cantidad === p.existencias;
            importe.textContent = dinero(p.precio * linea.cantidad);
            actualizar();
        }
        unidades.addEventListener('input', () => {
            if (unidades.value) {
                cambiar(Number(unidades.value));
            }
        });
        unidades.addEventListener('blur', () => cambiar(Number(unidades.value)));
        fila.append(elemento('span', 'nombre', p.nombre), importe, menos, cantidadProducto, masUno, quitar);
        detalle.append(fila);
        lineas.set(p.id, linea);
        cambiar(1);
        detalle.scrollTop = detalle.scrollHeight;
        return true;
    }

    function actualizar() {
        let suma = 0;
        for (const linea of lineas.values()) {
            suma += linea.precio * linea.cantidad;
        }
        const valor = pago.value === 'efectivo' ? recibido.value.trim().replace(',', '.') : '';
        const partes = valor.split('.');
        const centavos = Number(partes[0]) * 100 + Number((partes[1] || '').padEnd(2, '0'));
        const valido = /^\d+([.]\d{0,2})?$/.test(valor) && Number.isSafeInteger(centavos);
        const cambio = valido && centavos >= suma ? centavos - suma : null;
        let bloqueo = '';
        if (!config.moneda_ok) {
            bloqueo = errorMoneda;
        } else if (suma >= config.limite_cf && !identificacion()) {
            /* translators: %s: límite para facturar a consumidor final. */
            bloqueo = sprintf(__('Desde %s la SAT exige el NIT o CUI del comprador', 'felcore-fel'), dinero(config.limite_cf));
        } else if (valor && !valido) {
            bloqueo = __('Ingrese un monto con hasta dos decimales.', 'felcore-fel');
        } else if (valor && centavos < suma) {
            bloqueo = __('El monto recibido no alcanza para cubrir el total.', 'felcore-fel');
        }
        vacio.hidden = lineas.size > 0;
        avisoStock.textContent = '';
        estado.textContent = '';
        motivo.textContent = bloqueo;
        total.replaceChildren(__('Total', 'felcore-fel'), elemento('strong', '', dinero(suma)));
        efectivo.hidden = pago.value !== 'efectivo';
        vuelto.textContent = cambio === null ? '' : __('Vuelto', 'felcore-fel') + ' ' + dinero(cambio);
        consultarNit.disabled = !identificacion() || !!consultando;
        cobrar.disabled = guardando || !lineas.size || !!bloqueo;
        cobrar.textContent = (config.activa ? __('Cobrar y facturar', 'felcore-fel') : __('Cobrar', 'felcore-fel')) + ' ' + dinero(suma);
        return { suma, cambio };
    }

    window.addEventListener('beforeunload', evento => {
        if (lineas.size) {
            evento.preventDefault();
            evento.returnValue = '';
        }
    });

    function bloquear(valor) {
        catalogo.inert = detalle.inert = campos.inert = valor;
    }

    const claveVenta = 'felcore-pos-venta';
    let pendiente;

    function recordar(valor) {
        pendiente = valor;
        try {
            if (valor) {
                sessionStorage.setItem(claveVenta, JSON.stringify(valor));
            } else {
                sessionStorage.removeItem(claveVenta);
            }
        } catch (error) {
            // Sin almacenamiento, aún se puede reintentar en esta página.
        }
    }

    function recuperar() {
        try {
            const copia = JSON.parse(sessionStorage.getItem(claveVenta));
            if (copia?.datos?.venta && Array.isArray(copia.datos.lineas) && copia.datos.lineas.length &&
                copia.datos.lineas.every((linea, i) => linea?.cantidad && copia.productos[i]?.nombre !== undefined)) {
                pendiente = copia;
            }
        } catch (error) {
            // No hay una copia legible.
        }
        if (!pendiente) {
            nuevaVenta();
            return;
        }
        const { datos, productos, cambio } = pendiente;
        venta = datos.venta;
        caja.hidden = true;
        /* translators: %s: total de la venta. */
        const titulo = elemento('h2', '', sprintf(__('Hay una venta de %s sin confirmar', 'felcore-fel'), dinero(datos.total)));
        const resumen = elemento('div');
        datos.lineas.forEach(({ cantidad }, i) => {
            const p = productos[i];
            resumen.append(elemento('div', '', cantidad + ' × ' + p.nombre + ' · ' + dinero(p.precio)));
        });
        if (cambio !== null) {
            resumen.append(elemento('div', 'vuelto', __('Vuelto', 'felcore-fel') + ' ' + dinero(cambio)));
        }
        const aviso = mensaje('estado');
        const confirmar = boton(__('Confirmar venta', 'felcore-fel'), () => enviar(aviso, confirmar, descartar), 'principal');
        const descartar = boton(__('Descartar', 'felcore-fel'), () => {
            if (window.confirm(__('Revise «Últimas ventas» antes de descartar. La venta podría haberse guardado. ¿Desea descartarla?', 'felcore-fel'))) {
                recordar(null);
                nuevaVenta();
            }
        });
        resultado.replaceChildren(titulo, resumen, aviso, confirmar, descartar);
        confirmar.focus();
    }

    function guardar() {
        if (guardando || cobrar.disabled) {
            return;
        }
        if (!pendiente) {
            const { suma, cambio } = actualizar();
            if (cobrar.disabled) {
                return;
            }
            const datos = {
                venta,
                lineas: Array.from(lineas.values(), ({ id, cantidad }) => ({ id, cantidad })),
                nit: identificacion(),
                pago: pago.value,
                total: suma
            };
            const productos = Array.from(lineas.values(), ({ nombre, precio }) => ({ nombre, precio }));
            recordar({ datos, productos, cambio });
        }
        enviar(estado, cobrar);
    }

    async function enviar(aviso, confirmar, descartar) {
        const { datos, cambio } = pendiente;
        guardando = true;
        bloquear(true);
        confirmar.disabled = true;
        if (descartar) {
            descartar.disabled = true;
        }
        aviso.textContent = __('Guardando la venta…', 'felcore-fel');
        let pedido;
        try {
            try {
                pedido = await api('ventas', {}, datos);
            } catch (error) {
                if (error.status) {
                    throw error;
                }
                // La primera solicitud puede haber creado el pedido aunque se haya perdido la respuesta.
                aviso.textContent = __('Reintentando con la misma venta…', 'felcore-fel');
                pedido = await api('ventas', {}, datos);
            }
            if (!pedido?.id || !Number.isFinite(pedido.total)) {
                throw new Error(sinRespuesta);
            }
        } catch (error) {
            guardando = false;
            const rechazo = error.status >= 400 && error.status < 500 && ![401, 403].includes(error.status);
            bloquear(!rechazo);
            aviso.textContent = error.message;
            if (rechazo) {
                recordar(null);
                if (descartar) {
                    resultado.replaceChildren(aviso, boton(__('Nueva venta', 'felcore-fel'), nuevaVenta, 'principal'));
                }
            } else {
                aviso.append(' ', __('No se pudo confirmar el cobro. Reintente la misma venta.', 'felcore-fel'));
                if (descartar) {
                    descartar.disabled = false;
                }
            }
            confirmar.disabled = false;
            return;
        }
        recordar(null);
        lineas.clear();
        caja.hidden = true;
        resultado.hidden = false;
        buscar.value = categoria.value = '';
        cargar();
        mostrarVenta(pedido, cambio === null ? null : Math.max(0, cambio + datos.total - pedido.total));
    }

    function mostrarVenta(pedido, cambio) {
        const actual = venta;
        const titulo = elemento('h2', '', __('Venta guardada', 'felcore-fel') + ' #' + pedido.numero);
        titulo.tabIndex = -1;
        const resumen = elemento('div', 'total', __('Total', 'felcore-fel'));
        resumen.append(elemento('strong', '', dinero(pedido.total)));
        const factura = mensaje('factura');
        const nueva = boton(__('Nueva venta', 'felcore-fel'), nuevaVenta, 'principal');
        resultado.replaceChildren(titulo, resumen);
        if (cambio !== null) {
            resultado.append(elemento('strong', 'vuelto', __('Vuelto', 'felcore-fel') + ' ' + dinero(cambio)));
        }
        resultado.append(factura, nueva);
        titulo.focus();

        async function solicitar(certificar) {
            factura.textContent = certificar ? __('Certificando con la SAT…', 'felcore-fel') : __('Actualizando…', 'felcore-fel');
            const ruta = 'ventas/' + pedido.id;
            try {
                const respuesta = certificar ? await api(ruta + '/facturar', {}, {}) : await api(ruta);
                if (venta === actual) {
                    mostrar(respuesta);
                }
            } catch (error) {
                if (venta === actual) {
                    factura.replaceChildren(elemento('div', 'error', error.message), actualizarEstado());
                    if (certificar) {
                        factura.append(reintentar());
                    }
                }
            }
        }

        function actualizarEstado() {
            return boton(__('Actualizar', 'felcore-fel'), () => solicitar(false));
        }

        function reintentar() {
            return boton(__('Reintentar', 'felcore-fel'), () => solicitar(true));
        }

        function mostrar(datos) {
            const f = datos.factura;
            factura.replaceChildren(elemento('strong', '', estadoFactura(datos)));
            if (!f) {
                if (config.activa) {
                    factura.append(reintentar());
                }
                return;
            }
            if (f.estado === 'issued') {
                /* translators: 1: serie, 2: número de factura. */
                factura.append(
                    elemento('div', '', sprintf(__('Serie %1$s, número %2$s', 'felcore-fel'), f.serie, f.numero)),
                    elemento('div', '', __('Autorización', 'felcore-fel') + ' ' + f.autorizacion)
                );
                impresiones(factura, f, true);
            } else if (f.estado === 'failed') {
                const corregir = enlace(__('Corregir el NIT en el pedido', 'felcore-fel'), datos.url);
                corregir.target = '_blank';
                corregir.rel = 'noopener';
                factura.append(elemento('div', 'error', f.error), reintentar(), corregir);
            } else if (['pending', 'processing', 'uncertain', 'annulling'].includes(f.estado)) {
                factura.append(elemento('div', '', __('El estado de la factura se verificará automáticamente.', 'felcore-fel')), actualizarEstado());
            }
        }

        if (config.activa) {
            solicitar(true);
        } else {
            mostrar(pedido);
        }
    }

    function estadoFactura(pedido) {
        return pedido.factura ? pedido.factura.estado_texto : __('Sin factura', 'felcore-fel');
    }

    function nuevaVenta() {
        venta = uuid();
        guardando = false;
        bloquear(false);
        resultado.hidden = true;
        caja.hidden = false;
        nombres.clear();
        consultando = nit.value = recibido.value = '';
        receptor.textContent = estado.textContent = '';
        pago.value = 'efectivo';
        detalle.replaceChildren(vacio);
        actualizar();
        pos.scrollTop = carrito.scrollTop = 0;
        buscar.focus();
    }

    let marco, urlPdf;
    async function imprimir(url, aviso) {
        aviso.textContent = '';
        let archivo;
        try {
            const respuesta = await fetch(url);
            if (!respuesta.ok || !/^application\/pdf(?:\s*;|$)/i.test(respuesta.headers.get('Content-Type'))) {
                throw new Error();
            }
            archivo = await respuesta.blob();
        } catch (error) {
            aviso.textContent = __('No se pudo descargar el PDF. Intente de nuevo.', 'felcore-fel');
            return;
        }
        if (marco) {
            marco.remove();
        }
        if (urlPdf) {
            URL.revokeObjectURL(urlPdf);
        }
        urlPdf = URL.createObjectURL(archivo);
        if (navigator.pdfViewerEnabled === false) {
            window.open(urlPdf, '_blank', 'noopener');
            return;
        }
        const pdf = elemento('iframe', 'pdf');
        marco = pdf;
        pdf.tabIndex = -1;
        pdf.setAttribute('aria-hidden', 'true');
        function abrir() {
            if (marco === pdf) {
                window.open(urlPdf, '_blank', 'noopener');
            }
        }
        pdf.onerror = abrir;
        pdf.onload = () => {
            if (marco === pdf) {
                try {
                    pdf.contentWindow.print();
                } catch (error) {
                    abrir();
                }
            }
        };
        pdf.src = urlPdf;
        pos.append(pdf);
    }

    function impresiones(contenedor, f, grandes) {
        const aviso = mensaje('error');
        if (f && f.ticket) {
            contenedor.append(boton(grandes ? __('Imprimir ticket (80 mm)', 'felcore-fel') : __('Ticket', 'felcore-fel'), () => imprimir(f.ticket, aviso)));
        }
        if (f && f.carta) {
            contenedor.append(boton(grandes ? __('Imprimir carta', 'felcore-fel') : __('Carta', 'felcore-fel'), () => imprimir(f.carta, aviso)));
        }
        contenedor.append(aviso);
    }

    const historial = elemento('dialog', 'historial');
    const encabezado = elemento('div', 'cabecera');
    const tituloHistorial = elemento('h2', '', __('Últimas ventas', 'felcore-fel'));
    tituloHistorial.id = 'fcpos-titulo';
    historial.setAttribute('aria-labelledby', tituloHistorial.id);
    encabezado.append(tituloHistorial, boton(__('Cerrar', 'felcore-fel'), () => historial.close()));
    historial.append(encabezado);
    pos.append(historial);

    function mostrarFila(fila, pedido) {
        const f = pedido.factura;
        const datos = elemento('div');
        datos.append(elemento('strong', '', '#' + pedido.numero + ' · ' + dinero(pedido.total)),
            elemento('div', '', pedido.fecha), elemento('div', '', estadoFactura(pedido)));
        if (f && f.error) {
            datos.append(elemento('div', 'error', f.error));
        }
        const ver = enlace(__('Ver pedido', 'felcore-fel'), pedido.url);
        ver.target = '_blank';
        ver.rel = 'noopener';
        datos.append(ver);
        fila.replaceChildren(datos);
        if (config.activa && (!f || !['issued', 'annulled'].includes(f.estado))) {
            const texto = !f || f.estado === 'failed' ? __('Reintentar', 'felcore-fel') : __('Actualizar', 'felcore-fel');
            const aviso = mensaje('error');
            const accion = boton(texto, async () => {
                accion.disabled = true;
                aviso.textContent = '';
                try {
                    mostrarFila(fila, await api('ventas/' + pedido.id + '/facturar', {}, {}));
                } catch (error) {
                    aviso.textContent = error.message;
                    accion.disabled = false;
                }
            });
            datos.append(aviso);
            fila.append(accion);
        }
        impresiones(fila, f, false);
    }

    async function ultimasVentas() {
        const ventas = mensaje('ventas');
        historial.replaceChildren(encabezado, ventas);
        historial.showModal();
        ventas.textContent = __('Cargando ventas…', 'felcore-fel');
        try {
            const datos = await api('ventas');
            ventas.textContent = datos.ventas.length ? '' : __('No hay ventas.', 'felcore-fel');
            for (const pedido of datos.ventas) {
                const fila = elemento('div', 'venta');
                mostrarFila(fila, pedido);
                ventas.append(fila);
            }
        } catch (error) {
            ventas.textContent = error.message;
        }
    }

    recuperar();
    cargar();
})();
