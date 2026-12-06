/*
 * Puente de impresión (/pos/print-bridge): toma de la cola de la sucursal los tickets que mandan los celulares
 * y tablets, los imprime con QZ Tray y avisa el resultado. Sólo consulta la cola si QZ Tray está conectado:
 * así, con QZ Tray cerrado, el servidor da el puente por desconectado y los celulares imprimen por el navegador.
 *
 * El ciclo lo marca un Web Worker porque Chrome frena los temporizadores de las pestañas ocultas.
 */
(function (window, document) {
    'use strict';

    var config = window.PRINT_BRIDGE;
    var token = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
    var counts = {done: 0, failed: 0};
    var busy = false;
    var stopped = false;

    MesatekPrint.configure({
        certificate: config.routes.qzCertificate,
        sign: config.routes.qzSign,
        notify: function () {}
    });

    function status(state, title, detail) {
        var box = document.getElementById('status');
        box.setAttribute('data-state', state);
        document.getElementById('status-title').textContent = title;
        document.getElementById('status-detail').textContent = detail ? ' ' + detail : '';
    }

    function post(url, data) {
        return window.fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest'},
            body: JSON.stringify(data || {})
        }).then(function (response) {
            if (response.status === 419) {
                throw new SessionError();
            }
            if (!response.ok) {
                throw new Error('el servidor respondió ' + response.status);
            }
            return response.json();
        }).then(function (json) {
            if (json.error === 'Error Session') {
                throw new SessionError();
            }
            if (json.error) {
                throw new Error(json.error);
            }
            return json.result;
        });
    }

    function SessionError() {
        this.message = 'La sesión venció';
    }
    SessionError.prototype = Object.create(Error.prototype);

    function log(job, ok, detail) {
        var body = document.getElementById('log');
        var empty = body.querySelector('.empty');
        if (empty) {
            body.removeChild(empty.parentNode);
        }
        var row = document.createElement('tr');
        var cells = [new Date().toLocaleTimeString(), job.station, ok ? 'Impreso' : 'Error: ' + detail];
        cells.forEach(function (text, index) {
            var cell = document.createElement('td');
            cell.textContent = text;
            if (index === 2) {
                cell.className = ok ? 'ok' : 'bad';
            }
            row.appendChild(cell);
        });
        body.insertBefore(row, body.firstChild);
        while (body.children.length > 30) {
            body.removeChild(body.lastChild);
        }
        counts[ok ? 'done' : 'failed']++;
        document.getElementById('count-done').textContent = counts.done;
        document.getElementById('count-failed').textContent = counts.failed;
    }

    function printOne(job) {
        return MesatekPrint.printDirect(job).then(function () {
            log(job, true);
            return {printed: true};
        }, function (error) {
            var reason = MesatekPrint.reason(error);
            log(job, false, reason);
            return {printed: false, error: reason};
        }).then(function (result) {
            return post(config.routes.finish.replace('__ID__', job.id), result);
        });
    }

    function tick() {
        if (busy || stopped) {
            return;
        }
        busy = true;

        MesatekPrint.connect().then(function () {
            return post(config.routes.claim).then(function (jobs) {
                status('ok', 'Conectado: imprimiendo lo que llegue.', 'Última consulta ' + new Date().toLocaleTimeString() + '.');
                return jobs.reduce(function (chain, job) {
                    return chain.then(function () { return printOne(job); });
                }, Promise.resolve());
            });
        }).catch(function (error) {
            if (error instanceof SessionError) {
                stopped = true;
                status('error', 'La sesión venció.', 'Vuelva a ingresar al POS y abra de nuevo el puente.');
                var link = document.createElement('a');
                link.href = config.login;
                link.textContent = ' Ir al POS';
                document.getElementById('status-detail').appendChild(link);
                return;
            }
            status('error', 'No se puede imprimir.', MesatekPrint.reason(error) + '. Se reintenta solo.');
        }).then(function () {
            busy = false;
        });
    }

    function start() {
        var every = (config.pollSeconds || 2) * 1000;
        try {
            var source = 'setInterval(function () { postMessage(0); }, ' + every + ');';
            var worker = new Worker(URL.createObjectURL(new Blob([source], {type: 'text/javascript'})));
            worker.onmessage = tick;
        } catch (e) {
            window.setInterval(tick, every);
        }
        tick();
    }

    start();
})(window, document);
