/*
 * Impresión de tickets en las comandas de la sucursal. Lo usan el POS y el panel (prueba de impresión).
 *
 * Cada trabajo (ver PrintController::jobs) dice cómo imprimir:
 *   - mode "browser", silent false: el ticket HTML se carga en un iframe oculto y se abre el diálogo de impresión
 *     (o sale directo si Chrome se abrió con --kiosk-printing).
 *   - mode "browser", silent true: QZ Tray imprime el HTML en la impresora instalada (printer, o la predeterminada)
 *     sin diálogo.
 *   - mode "network": QZ Tray envía los bytes ESC/POS (data, en base64) a host:port.
 * Si QZ Tray falla (no está abierto, la impresora no responde...) se avisa y se imprime por el navegador.
 * En celulares y tablets no existe QZ Tray (canUseQz): el POS deja esos tickets en la cola del puente de impresión
 * (ver ticket-print.js) y, si no hay puente, se imprimen por el navegador sin intentar QZ Tray.
 *
 * Requiere js/vendor/qz-tray.js. Sin jQuery.
 */
(function (window, document) {
    'use strict';

    var settings = {
        certificate: null,  // URL del certificado de QZ Tray
        sign: null,         // URL que firma los mensajes de QZ Tray
        notify: function (message) { window.alert(message); }
    };
    var connecting = null;
    var securityReady = false;

    function configure(options) {
        for (var key in options) {
            if (Object.prototype.hasOwnProperty.call(options, key)) {
                settings[key] = options[key];
            }
        }
    }

    function fetchText(url) {
        return window.fetch(url, {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(function (response) { return response.ok ? response.text() : ''; })
            .catch(function () { return ''; });
    }

    /* Certificado y firma: si el servidor no tiene certificado responde vacío y QZ Tray pide permiso. */
    function setupSecurity() {
        if (securityReady || !settings.certificate) {
            return;
        }
        securityReady = true;
        qz.security.setCertificatePromise(function (resolve) {
            fetchText(settings.certificate).then(resolve);
        });
        qz.security.setSignatureAlgorithm('SHA512');
        qz.security.setSignaturePromise(function (toSign) {
            return function (resolve) {
                var separator = settings.sign.indexOf('?') === -1 ? '?' : '&';
                fetchText(settings.sign + separator + 'request=' + encodeURIComponent(toSign)).then(resolve);
            };
        });
    }

    function connect() {
        if (typeof window.qz === 'undefined') {
            return Promise.reject(new Error('no se cargó la librería de QZ Tray'));
        }
        if (qz.websocket.isActive()) {
            return Promise.resolve();
        }
        if (!connecting) {
            setupSecurity();
            connecting = qz.websocket.connect({retries: 1, delay: 1}).then(function () {
                connecting = null;
            }, function (error) {
                connecting = null;
                throw new Error('QZ Tray no está abierto en esta computadora (' + reason(error) + ')');
            });
        }
        return connecting;
    }

    function reason(error) {
        return (error && (error.message || error.toString())) || 'error desconocido';
    }

    /* ESC/POS crudo a la impresora de red. */
    function printNetwork(job) {
        return connect().then(function () {
            var config = qz.configs.create({host: job.host, port: parseInt(job.port, 10) || 9100});
            return qz.print(config, [{type: 'raw', format: 'command', flavor: 'base64', data: job.data}]);
        });
    }

    /* HTML a una impresora instalada, sin diálogo. */
    function printSilent(job) {
        return connect().then(function () {
            return job.printer ? job.printer : qz.printers.getDefault();
        }).then(function (printer) {
            if (!printer) {
                throw new Error('no hay una impresora predeterminada');
            }
            // El puente de impresión trae el HTML ya armado; el POS lo pide a la URL del ticket
            var html = job.html ? Promise.resolve(job.html) : fetchText(job.url);
            return html.then(function (html) {
                if (!html || html.indexOf('data-empty') === -1) {
                    throw new Error('no se pudo obtener el ticket');
                }
                if (html.indexOf('data-empty="1"') !== -1) {
                    return null;
                }
                var width = parseInt(job.width, 10) || 80;
                var config = qz.configs.create(printer, {units: 'mm', margins: 0, size: {width: width}, scaleContent: true});
                return qz.print(config, [{type: 'pixel', format: 'html', flavor: 'plain', data: html, options: {pageWidth: width}}]);
            });
        });
    }

    /* Diálogo de impresión del navegador con el ticket HTML en un iframe oculto. */
    function printBrowser(url) {
        return new Promise(function (resolve) {
            var frame = document.createElement('iframe');
            var finished = false;

            function cleanup() {
                if (finished) {
                    return;
                }
                finished = true;
                if (frame.parentNode) {
                    frame.parentNode.removeChild(frame);
                }
                resolve();
            }

            frame.setAttribute('aria-hidden', 'true');
            frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden;';
            frame.onload = function () {
                var doc = frame.contentDocument;
                var win = frame.contentWindow;
                var body = doc && doc.body;

                // Sesión vencida u otro error: el servidor responde JSON en lugar del ticket
                if (!body || !body.hasAttribute('data-empty')) {
                    settings.notify('NO SE PUDO IMPRIMIR EL TICKET');
                    cleanup();
                    return;
                }
                // Nada que imprimir
                if (body.getAttribute('data-empty') === '1') {
                    cleanup();
                    return;
                }

                win.onafterprint = cleanup;
                win.focus();
                win.print();
                // Respaldo por si el navegador no dispara afterprint
                setTimeout(cleanup, 60000);
            };
            frame.onerror = function () {
                settings.notify('NO SE PUDO IMPRIMIR EL TICKET');
                cleanup();
            };
            frame.src = url;
            document.body.appendChild(frame);
        });
    }

    /*
     * Ante un fallo de QZ Tray avisa y, salvo fallback: false, imprime por el navegador para no perder el ticket.
     * Resuelve true si imprimió por la vía configurada.
     */
    function withFallback(job, promise, fallback) {
        return promise.then(function () { return true; }, function (error) {
            var where = job.mode === 'network' ? ' (' + job.host + ':' + job.port + ')' : '';
            var message = 'NO SE PUDO IMPRIMIR EN ' + String(job.station).toUpperCase() + where + ': ' + reason(error);
            if (fallback === false || !job.url) {
                settings.notify(message);
                return false;
            }
            settings.notify(message + '. SE ABRE LA IMPRESIÓN DEL NAVEGADOR.');
            return printBrowser(job.url).then(function () { return false; });
        });
    }

    /*
     * Ejecuta los trabajos uno tras otro. Los del navegador con diálogo se juntan en un solo diálogo
     * (una hoja por comanda), como antes. done se llama siempre al terminar.
     * options.fallback = false: si QZ Tray falla sólo avisa (prueba de impresión).
     * options.qz = false (o un celular): todo se imprime con el diálogo del navegador.
     * La promesa resuelve true si todo salió por la vía configurada.
     */
    function run(jobs, done, options) {
        jobs = jobs || [];
        options = options || {};
        var ok = true;
        var qz = options.qz !== false && canUseQz();
        var dialog = jobs.filter(function (job) { return !qz || (job.mode !== 'network' && !job.silent); });
        var direct = jobs.filter(function (job) { return qz && (job.mode === 'network' || job.silent); });
        var chain = Promise.resolve();

        direct.forEach(function (job) {
            chain = chain.then(function () {
                return withFallback(job, job.mode === 'network' ? printNetwork(job) : printSilent(job), options.fallback)
                    .then(function (printed) { ok = ok && printed; });
            });
        });
        if (dialog.length) {
            chain = chain.then(function () { return printBrowser(mergeUrls(dialog)); });
        }

        return chain.catch(function (error) {
            ok = false;
            settings.notify('NO SE PUDO IMPRIMIR: ' + reason(error));
        }).then(function () {
            if (typeof done === 'function') {
                done();
            }
            return ok;
        });
    }

    /* Las URLs de un mismo ticket sólo difieren en ?stations=: se juntan en una con todas las comandas. */
    function mergeUrls(jobs) {
        if (jobs.length === 1) {
            return jobs[0].url;
        }
        var url = new URL(jobs[0].url, window.location.href);
        var ids = jobs.map(function (job) { return job.id; }).filter(function (id) { return id; });
        url.searchParams.set('stations', ids.join(','));
        return url.toString();
    }

    /* Celulares y tablets (también el iPad, que se presenta como Mac con pantalla táctil): sin QZ Tray. */
    function canUseQz() {
        var agent = window.navigator.userAgent || '';
        if (/Android|iPhone|iPad|iPod|Mobile|Silk|Kindle/i.test(agent)) {
            return false;
        }
        return !(/Macintosh/.test(agent) && window.navigator.maxTouchPoints > 1);
    }

    /* Un trabajo sin diálogo ni respaldo por el navegador: lo usa el puente de impresión. */
    function printDirect(job) {
        return job.mode === 'network' ? printNetwork(job) : printSilent(job);
    }

    window.MesatekPrint = {
        configure: configure,
        run: run,
        connect: connect,
        canUseQz: canUseQz,
        printDirect: printDirect,
        printBrowser: printBrowser,
        reason: reason
    };
})(window, document);
