{{-- Prueba de impresión de una comanda (con los datos del formulario, aunque no estén guardados). --}}
@push('scripts')
    <script src="@versioned('js/vendor/qz-tray.js')"></script>
    <script src="@versioned('js/print/mesatek-print.js')"></script>
    <script>
        MesatekPrint.configure({
            certificate: @js(route('admin.qz.certificate')),
            sign: @js(route('admin.qz.sign')),
        });

        /** station: {name, mode, ip_address, port, printer_name, silent, branch_id, width}. Resuelve true si imprimió. */
        window.printStationTest = async function (station) {
            const params = new URLSearchParams({
                name: station.name || '', mode: station.mode, ip_address: station.ip_address || '',
                port: station.port || 9100, branch_id: station.branch_id || '',
            });
            const url = @js(route('admin.print_stations.test')) + '?' + params;
            const job = {
                id: 0, station: station.name || 'Comanda', mode: station.mode,
                silent: station.mode === 'network' || !!station.silent, printer: station.printer_name || '',
                host: station.ip_address || '', port: station.port || 9100, width: station.width || 80, url: url, data: '',
            };

            if (station.mode === 'network') {
                if (!station.ip_address) {
                    alert('Ingrese la IP de la impresora.');
                    return false;
                }
                const response = await fetch(url + '&format=escpos', {headers: {Accept: 'application/json'}, credentials: 'same-origin'});
                const json = await response.json().catch(() => null);
                if (!response.ok || !json || json.error) {
                    alert(json?.message || json?.error || 'No se pudo preparar la página de prueba.');
                    return false;
                }
                job.data = json.result.data;
            }

            return MesatekPrint.run([job], null, {fallback: false});
        };

        /** Botón «Probar impresión»: estado mientras imprime. */
        window.printTestButton = function (read) {
            return {
                testing: false,
                result: null,
                async test() {
                    this.testing = true;
                    this.result = null;
                    try {
                        this.result = await window.printStationTest(read()) ? 'ok' : 'error';
                    } finally {
                        this.testing = false;
                    }
                },
            };
        };
    </script>
@endpush
