@extends('admin.layout')

@section('title', $station->exists ? 'Comanda · '.$station->name : 'Nueva comanda')

@section('content')
@php
    $widths = \App\Models\Branch::pluck('paper_width', 'id')->map(fn ($w) => (int) $w === 58 ? 58 : 80);
@endphp
<form method="POST" action="{{ $station->exists ? route('admin.print_stations.update', $station) : route('admin.print_stations.store') }}"
      class="max-w-3xl space-y-5"
      x-data="{
          name: @js(old('name', $station->name)),
          branch: @js((string) old('branch_id', $station->branch_id)),
          mode: @js(old('mode', $station->mode)),
          ip: @js(old('ip_address', $station->ip_address)),
          port: @js(old('port', $station->port ?: 9100)),
          printer: @js(old('printer_name', $station->printer_name)),
          silent: @js((bool) old('silent', $station->silent)),
          widths: @js($widths),
      }">
    @csrf
    @if ($station->exists) @method('PUT') @endif

    <section class="card p-6">
        <h2 class="mb-4 font-bold">Comanda</h2>
        <div class="grid gap-4 sm:grid-cols-2">
            @if ($station->exists)
                <div>
                    <span class="label">Sucursal</span>
                    <p class="py-2 font-semibold">{{ $station->branch?->name }}</p>
                </div>
            @else
                <div>
                    <label class="label" for="branch_id">Sucursal <span class="text-brand-600">*</span></label>
                    <select id="branch_id" name="branch_id" class="field @error('branch_id') border-red-400 @enderror" x-model="branch" required>
                        <option value="">Seleccione...</option>
                        @foreach ($branches as $id => $branchName)
                            <option value="{{ $id }}">{{ $branchName }}</option>
                        @endforeach
                    </select>
                </div>
            @endif

            @if ($station->is_default)
                <div>
                    <span class="label">Nombre</span>
                    <p class="py-2 font-semibold">{{ $station->name }} <span class="badge bg-slate-100 text-muted">Por defecto</span></p>
                    <p class="text-xs text-muted">Aquí salen las notas de venta, facturas y precuentas.</p>
                </div>
            @else
                <div>
                    <label class="label" for="name">Nombre <span class="text-brand-600">*</span></label>
                    <input id="name" name="name" class="field @error('name') border-red-400 @enderror" x-model="name" maxlength="60" placeholder="Ej.: Cocina, Barra, Parrilla" required>
                </div>
                <x-admin.field name="status" label="Estado" type="select" :options="['ACTIVE' => 'Activa', 'INACTIVE' => 'Inactiva (no imprime)']" :value="$station->status" />
            @endif
        </div>
    </section>

    <section class="card p-6">
        <h2 class="font-bold">Cómo imprime</h2>
        <p class="mb-4 text-sm text-muted">Por el navegador usa la impresora instalada en la computadora de la caja. Por IP envía el ticket directo a una ticketera de red con QZ Tray (debe estar abierto en la caja).</p>

        <div class="grid gap-3 sm:grid-cols-2">
            <label class="cursor-pointer rounded-lg border p-4" :class="mode === 'browser' ? 'border-brand-500 bg-brand-50' : 'border-line'">
                <input type="radio" name="mode" value="browser" x-model="mode" class="mr-1 accent-brand-500">
                <span class="font-semibold"><i class="fa fa-globe"></i> Normal (navegador)</span>
                <span class="mt-1 block text-xs text-muted">Ticketera USB o impresora instalada en Windows.</span>
            </label>
            <label class="cursor-pointer rounded-lg border p-4" :class="mode === 'network' ? 'border-brand-500 bg-brand-50' : 'border-line'">
                <input type="radio" name="mode" value="network" x-model="mode" class="mr-1 accent-brand-500">
                <span class="font-semibold"><i class="fa fa-wifi"></i> IP (QZ Tray)</span>
                <span class="mt-1 block text-xs text-muted">Ticketera de red: siempre sale sin diálogo.</span>
            </label>
        </div>

        {{-- Por IP --}}
        <div class="mt-4 grid gap-4 sm:grid-cols-3" x-show="mode === 'network'" x-cloak>
            <div class="sm:col-span-2">
                <label class="label" for="ip_address">IP de la impresora <span class="text-brand-600">*</span></label>
                <input id="ip_address" name="ip_address" class="field @error('ip_address') border-red-400 @enderror" x-model="ip" placeholder="192.168.0.200" inputmode="decimal" :required="mode === 'network'" :disabled="mode !== 'network'">
            </div>
            <div>
                <label class="label" for="port">Puerto</label>
                <input id="port" name="port" type="number" min="1" max="65535" class="field @error('port') border-red-400 @enderror" x-model="port" :disabled="mode !== 'network'">
                <p class="mt-1 text-xs text-muted">Normalmente 9100.</p>
            </div>
        </div>

        {{-- Por el navegador --}}
        <div class="mt-4 space-y-3" x-show="mode === 'browser'" x-cloak>
            <label class="flex cursor-pointer items-start gap-2 text-sm">
                <input type="hidden" name="silent" value="0">
                <input type="checkbox" name="silent" value="1" x-model="silent" class="mt-0.5 h-4 w-4 accent-brand-500">
                <span>
                    <span class="font-semibold">Impresión silenciosa</span>
                    <span class="block text-xs text-muted">Imprime sin mostrar el diálogo, con QZ Tray. Sin marcar, el navegador muestra el diálogo de impresión.</span>
                </span>
            </label>
            <div x-show="silent" x-cloak>
                <label class="label" for="printer_name">Impresora</label>
                <input id="printer_name" name="printer_name" class="field @error('printer_name') border-red-400 @enderror" x-model="printer" maxlength="120" placeholder="Vacío = impresora predeterminada de Windows" :disabled="mode !== 'browser'">
                <p class="mt-1 text-xs text-muted">Nombre exacto como aparece en Windows (Configuración › Impresoras), por ejemplo «POS-80».</p>
            </div>
        </div>
    </section>

    <div class="flex flex-wrap items-center gap-2"
         x-data="printTestButton(() => ({ name: name || 'Comanda', mode, ip_address: ip, port, printer_name: printer, silent, branch_id: branch, width: widths[branch] || 80 }))">
        <button class="btn-primary"><i class="fa fa-save"></i> Guardar</button>
        <button type="button" class="btn-secondary" @click="test()" :disabled="testing">
            <i class="fa" :class="testing ? 'fa-spinner fa-spin' : 'fa-print'"></i> Probar impresión
        </button>
        <a href="{{ route('admin.print_stations.index') }}" class="btn-secondary">Cancelar</a>
        <span class="text-sm text-green-700" x-show="result === 'ok'" x-cloak><i class="fa fa-check-circle"></i> Prueba enviada.</span>
        <span class="text-sm text-red-700" x-show="result === 'error'" x-cloak><i class="fa fa-times-circle"></i> No se pudo imprimir.</span>
    </div>
</form>

@include('admin.print_stations._test-script')
@endsection
