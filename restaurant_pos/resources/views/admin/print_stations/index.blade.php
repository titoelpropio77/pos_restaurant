@extends('admin.layout')

@section('title', 'Comandas')

@section('content')
    <p class="mb-4 max-w-3xl text-sm text-muted">
        Impresoras de cada sucursal. En la comanda <b>Caja</b> salen las notas de venta, facturas y precuentas; en las demás,
        los productos que se les asignan en cada producto («Imprime en»). Cada comanda imprime por el <b>navegador</b> de la caja
        o por <b>IP</b> con QZ Tray instalado en la computadora de la caja.
    </p>

    <div class="space-y-5">
        @foreach ($branches as $branch)
            @php $list = $stations->get($branch->id, collect()); @endphp
            <section class="card overflow-x-auto">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-5 py-3">
                    <h2 class="font-bold">{{ $branch->name }} <span class="text-sm font-normal text-muted">· papel {{ (int) $branch->paper_width === 58 ? 58 : 80 }} mm</span></h2>
                    @can('print_stations.create')
                        <a href="{{ route('admin.print_stations.create', ['branch' => $branch->id]) }}" class="btn-primary btn-small"><i class="fa fa-plus"></i> Nueva comanda</a>
                    @endcan
                </div>
                <table class="data-table">
                    <thead>
                        <tr><th>Comanda</th><th>Imprime por</th><th>Destino</th><th class="text-right">Productos</th><th>Estado</th><th class="w-1"></th></tr>
                    </thead>
                    <tbody>
                        @foreach ($list as $station)
                            <tr>
                                <td class="font-semibold">
                                    {{ $station->name }}
                                    @if ($station->is_default)
                                        <span class="badge bg-slate-100 text-muted" title="Notas de venta, facturas y precuentas">Por defecto</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($station->isNetwork())
                                        <span class="badge bg-blue-100 text-blue-800"><i class="fa fa-wifi"></i> IP · QZ Tray</span>
                                    @else
                                        <span class="badge bg-slate-100 text-ink"><i class="fa fa-globe"></i> Navegador</span>
                                    @endif
                                    @if ($station->isSilent())
                                        <span class="badge bg-green-100 text-green-800"><i class="fa fa-volume-off"></i> Silenciosa</span>
                                    @endif
                                </td>
                                <td class="tabular-nums">
                                    @if ($station->isNetwork())
                                        {{ $station->ip_address }}:{{ $station->port }}
                                    @elseif ($station->silent)
                                        {{ $station->printer_name ?: 'Impresora predeterminada' }}
                                    @else
                                        <span class="text-muted">Diálogo de impresión</span>
                                    @endif
                                </td>
                                <td class="num">{{ $station->is_default && ! $station->products_count ? '—' : $station->products_count }}</td>
                                <td><x-admin.status :value="$station->status" /></td>
                                <td class="whitespace-nowrap text-right">
                                    <span x-data="printTestButton(() => (@js([
                                        'name' => $station->name, 'mode' => $station->mode, 'ip_address' => $station->ip_address,
                                        'port' => $station->port, 'printer_name' => $station->printer_name, 'silent' => $station->silent,
                                        'branch_id' => $station->branch_id, 'width' => (int) $branch->paper_width === 58 ? 58 : 80,
                                    ])))">
                                        <button type="button" class="btn-secondary btn-small" @click="test()" :disabled="testing" title="Probar impresión">
                                            <i class="fa" :class="testing ? 'fa-spinner fa-spin' : (result === 'ok' ? 'fa-check text-green-700' : (result === 'error' ? 'fa-times text-red-700' : 'fa-print'))"></i> Probar
                                        </button>
                                    </span>
                                    @can('print_stations.update')
                                        <a href="{{ route('admin.print_stations.edit', $station) }}" class="btn-secondary btn-small" title="Editar"><i class="fa fa-pencil"></i></a>
                                    @endcan
                                    @if (! $station->is_default)
                                        @can('print_stations.delete')
                                            <form method="POST" action="{{ route('admin.print_stations.destroy', $station) }}" class="inline"
                                                  onsubmit="return confirm('¿Eliminar la comanda {{ $station->name }}? Sus productos dejarán de imprimirse ahí.')">
                                                @csrf @method('DELETE')
                                                <button class="btn-danger btn-small" title="Eliminar"><i class="fa fa-trash-o"></i></button>
                                            </form>
                                        @endcan
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        @endforeach
    </div>

    <section class="card mt-5 p-6 text-sm">
        <h2 class="mb-2 font-bold"><i class="fa fa-info-circle"></i> Impresión por IP o silenciosa con QZ Tray</h2>
        <ol class="list-decimal space-y-1 pl-5 text-muted">
            <li>Instale y abra <b>QZ Tray</b> en la computadora de la caja (queda junto al reloj de Windows).</li>
            <li>Verifique que la impresora responde: en PowerShell, <code>Test-NetConnection 192.168.0.200 -Port 9100</code> debe decir <code>TcpTestSucceeded : True</code>.</li>
            <li>Configure la comanda con la IP y el puerto (normalmente 9100) y pulse <b>Probar</b>.</li>
            <li>La primera vez QZ Tray pregunta si permite la conexión. Para que no pregunte más, el técnico genera el certificado
                (<code>php artisan qz:certificate</code>) y lo copia como <code>override.crt</code> en la carpeta de QZ Tray.</li>
        </ol>
    </section>

    @include('admin.print_stations._test-script')
@endsection
