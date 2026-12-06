/*
 * Impresión de tickets (comandas, precuentas y notas de venta) en las comandas de la sucursal.
 * El servidor dice qué imprimir en cada comanda y cómo (navegador, silenciosa o por IP con QZ Tray);
 * MesatekPrint (js/print/mesatek-print.js) lo ejecuta.
 */
(function (window, $) {
    'use strict';

    MesatekPrint.configure({
        certificate: ROUTES.qzCertificate,
        sign: ROUTES.qzSign,
        notify: function (message) { alertify.error(message); }
    });

    /** done: se llama al terminar (impreso, sin nada que imprimir o con error). */
    function print(type, params, done) {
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
