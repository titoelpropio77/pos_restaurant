{{-- Página de prueba de una comanda que imprime por el navegador. --}}
@extends('pos.tickets.layout')

@section('title', 'Prueba de impresión')

@section('content')
    <div class="ticket">
        <div class="center bold inverse">PRUEBA</div>
        <div class="center huge" style="margin-top: 1mm;">{{ mb_strtoupper($station->name) }}</div>
        @if ($branch)<div class="center">{{ $branch->name }}</div>@endif
        <hr class="rule">
        <div>Modo: {{ \App\Models\PrintStation::MODES[$station->mode] ?? $station->mode }}</div>
        <div>Papel: {{ $width }} mm</div>
        <div>Fecha: {{ $printedAt->format('d/m/Y H:i') }}</div>
        <hr class="rule">
        <div>Acentos: áéíóú ÁÉÍÓÚ ñ Ñ ¿? ¡!</div>
        <div class="bold">Negrita</div>
        <div class="big">Grande</div>
        <hr class="rule-solid">
        <div class="center">Si lee esto, la comanda imprime bien.</div>
    </div>
@endsection
