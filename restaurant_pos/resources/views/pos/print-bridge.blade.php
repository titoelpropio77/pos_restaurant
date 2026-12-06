{{-- Puente de impresión: queda abierto en la computadora de la sucursal que tiene QZ Tray. --}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Puente de impresión · {{ config('app.name') }}</title>
    @include('partials.brand')
    <style>
        :root { --ink: #14213d; --amber: #e8961c; --cream: #faf7f2; --slate: #4a5468; --line: #e7e0d4; --ok: #1f9d55; --bad: #d64545; }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--cream); color: var(--slate); font: 15px/1.5 "Inter", -apple-system, "Segoe UI", Roboto, Arial, sans-serif; }
        header { background: var(--ink); color: #fff; padding: 14px 24px; display: flex; align-items: center; gap: 16px; }
        header img { height: 30px; }
        header .branch { margin-left: auto; color: #a9b3c6; }
        main { max-width: 760px; margin: 0 auto; padding: 24px; }
        h1, h2 { font-family: "Space Grotesk", "Inter", sans-serif; color: var(--ink); margin: 0 0 8px; }
        h1 { font-size: 26px; }
        h2 { font-size: 17px; margin-top: 28px; }
        .status { display: flex; align-items: center; gap: 12px; background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 16px 18px; margin: 16px 0; }
        .dot { width: 14px; height: 14px; border-radius: 50%; background: #a9b3c6; flex: none; }
        .status[data-state="ok"] .dot { background: var(--ok); box-shadow: 0 0 0 4px rgba(31, 157, 85, .15); }
        .status[data-state="error"] .dot { background: var(--bad); box-shadow: 0 0 0 4px rgba(214, 69, 69, .15); }
        .status strong { color: var(--ink); display: block; }
        .counters { display: flex; gap: 12px; }
        .counter { flex: 1; background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 12px 16px; }
        .counter b { display: block; font: 600 24px "Space Grotesk", sans-serif; color: var(--ink); }
        table { width: 100%; border-collapse: collapse; background: #fff; border: 1px solid var(--line); border-radius: 12px; overflow: hidden; }
        th, td { text-align: left; padding: 8px 12px; border-bottom: 1px solid var(--line); font-size: 14px; }
        th { background: #f5f0e7; color: var(--ink); font-weight: 600; }
        td.ok { color: var(--ok); font-weight: 600; }
        td.bad { color: var(--bad); font-weight: 600; }
        .empty { color: #626c80; text-align: center; padding: 18px; }
        .help { font-size: 14px; }
        .help li { margin-bottom: 4px; }
        a { color: var(--ink); }
    </style>
</head>
<body>
<header>
    <img src="{{ asset('assets/brand/logo-dark.png') }}" alt="{{ config('app.name') }}">
    <span class="branch">Sucursal: <strong>{{ $branch }}</strong></span>
</header>
<main>
    <h1>Puente de impresión</h1>
    <p>Mientras esta página esté abierta, esta computadora imprime con QZ Tray las comandas que se mandan desde
        celulares y tablets de la sucursal.</p>

    <div class="status" id="status" data-state="idle" role="status" aria-live="polite">
        <span class="dot"></span>
        <div><strong id="status-title">Conectando con QZ Tray…</strong><span id="status-detail"></span></div>
    </div>

    <div class="counters">
        <div class="counter"><b id="count-done">0</b>Impresos</div>
        <div class="counter"><b id="count-failed">0</b>Con error</div>
    </div>

    <h2>Últimos tickets</h2>
    <table>
        <thead><tr><th>Hora</th><th>Comanda</th><th>Resultado</th></tr></thead>
        <tbody id="log"><tr><td colspan="3" class="empty">Todavía no llegó nada.</td></tr></tbody>
    </table>

    <h2>Para que no se detenga</h2>
    <ul class="help">
        <li>Deje esta página abierta en su propia ventana (no minimizada) y QZ Tray abierto.</li>
        <li>No hace falta tener esta pestaña a la vista: puede seguir usando el POS en otra ventana.</li>
        <li>Si la computadora se suspende o se cierra esta página, los celulares imprimen con el navegador.</li>
    </ul>
</main>

<script src="@versioned('js/vendor/qz-tray.js')"></script>
<script src="@versioned('js/print/mesatek-print.js')"></script>
<script>
    window.PRINT_BRIDGE = @json(['routes' => $routes, 'pollSeconds' => $pollSeconds, 'login' => route('pos.index')]);
</script>
<script src="@versioned('js/pos/print-bridge.js')"></script>
</body>
</html>
