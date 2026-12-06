/*
 * Impresión de tickets (comandas, precuentas y notas de venta) en las comandas de la sucursal.
 * El servidor dice qué imprimir en cada comanda y cómo (navegador, silenciosa o por IP con QZ Tray);
 * MesatekPrint (js/print/mesatek-print.js) lo ejecuta.
 *
 * Celulares y tablets no tienen QZ Tray: mandan los tickets sin diálogo (comandas por IP o silenciosas) a la cola
 * de la sucursal, que imprime la computadora con el puente de impresión abierto, y después siguen cómo le fue.
 */
(function (window, $) {
    'use strict';

    MesatekPrint.configure({
        certificate: ROUTES.qzCertificate,
        sign: ROUTES.qzSign,
        notify: function (message) { alertify.error(message); }
    });

    /** Cada cuánto y hasta cuándo se consulta cómo le fue a los tickets encolados. */
    var STATUS_EVERY = 2000;
    var STATUS_FOR = 40000;

    /** done: se llama al terminar (impreso, sin nada que imprimir o con error). */
    function print(type, params, done) {
        if (!MesatekPrint.canUseQz()) {
            queue(type, params, done);
            return;
        }
        $.get(ROUTES.printJobs, $.extend({type: type}, params || {}))
            .done(function (res) {
                var json = typeof res === 'string' ? JSON.parse(res) : res;
                if (!json || json.error) {
                    alertify.error(json && json.error ? json.error : 'NO SE PUDO IMPRIMIR EL TICKET');
                    finish(done);
                    return;
                }
                MesatekPrint.run(json.result || [], done);
            })
            .fail(function () {
                alertify.error('NO SE PUDO IMPRIMIR EL TICKET');
                finish(done);
            });
    }

    function queue(type, params, done) {
        $.post(ROUTES.printQueue, $.extend({type: type}, params || {}))
            .done(function (res) {
                var json = typeof res === 'string' ? JSON.parse(res) : res;
                if (!json || json.error) {
                    alertify.error(json && json.error ? json.error : 'NO SE PUDO IMPRIMIR EL TICKET');
                    finish(done);
                    return;
                }
                var result = json.result || {};
                var jobs = result.jobs || [];
                var silent = jobs.filter(function (job) { return job.silent; });

                if (!result.bridge && silent.length) {
                    alertify.error('LA COMPUTADORA DE IMPRESIÓN NO ESTÁ CONECTADA (' + names(silent) +
                        '). SE ABRE LA IMPRESIÓN DEL NAVEGADOR.');
                }
                if (result.queued && result.queued.length) {
                    alertify.success('ENVIADO A IMPRIMIR: ' + names(result.queued));
                    watch(result.queued);
                }
                MesatekPrint.run(jobs, done, {qz: false});
            })
            .fail(function () {
                alertify.error('NO SE PUDO IMPRIMIR EL TICKET');
                finish(done);
            });
    }

    /** Avisa si el puente no pudo imprimir algún ticket o si sigue esperando. */
    function watch(queued) {
        var ids = queued.map(function (job) { return job.id; });
        var started = Date.now();

        function check() {
            $.get(ROUTES.printQueueStatus, {ids: ids.join(',')}).done(function (res) {
                var json = typeof res === 'string' ? JSON.parse(res) : res;
                var waiting = [];
                ((json && json.result) || []).forEach(function (job) {
                    if (job.status === 'failed' || job.status === 'expired') {
                        alertify.error('NO SE PUDO IMPRIMIR EN ' + String(job.station).toUpperCase() + ': ' + job.error);
                    } else if (job.status !== 'done') {
                        waiting.push(job);
                    }
                });
                ids = waiting.map(function (job) { return job.id; });
                if (!ids.length) {
                    return;
                }
                if (Date.now() - started >= STATUS_FOR) {
                    alertify.error('LA COMPUTADORA DE IMPRESIÓN AÚN NO IMPRIME: ' + names(waiting) +
                        '. REVISE QUE EL PUENTE DE IMPRESIÓN Y QZ TRAY ESTÉN ABIERTOS.');
                    return;
                }
                setTimeout(check, STATUS_EVERY);
            });
        }

        setTimeout(check, STATUS_EVERY);
    }

    function names(jobs) {
        return jobs.map(function (job) { return String(job.station).toUpperCase(); }).join(', ');
    }

    function finish(done) {
        if (typeof done === 'function') {
            done();
        }
    }

    window.TicketPrint = {
        /** Comanda de los productos recién enviados a una mesa. */
        tableOrder: function (table, ticket, date, done) {
            print('table-order', {table: table, ticket: ticket, date: date}, done);
        },
        /** Comanda de una venta directa. */
        saleOrder: function (sale, done) {
            print('sale-order', {sale: sale}, done);
        },
        /** Nota de venta o factura; copy = true al reimprimir. */
        receipt: function (sale, done, copy) {
            print('receipt', copy ? {sale: sale, copy: 1} : {sale: sale}, done);
        },
        /** Precuenta de una mesa abierta. */
        preBill: function (table, date, done) {
            print('pre-bill', {table: table, date: date}, done);
        }
    };
})(window, jQuery);
