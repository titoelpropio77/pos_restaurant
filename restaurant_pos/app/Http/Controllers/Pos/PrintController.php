<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\PrintJob;
use App\Models\PrintStation;
use App\Models\Sale;
use App\Services\Printing\EscPos;
use App\Services\Printing\EscPosTickets;
use App\Services\Printing\OrderTickets;
use App\Services\Printing\PrintQueue;
use App\Support\PosContext;
use App\Support\PosResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Tickets de las comandas de la sucursal.
 *
 * jobs() responde (con el contrato JSON del POS) qué imprimir en cada comanda y cómo: por el navegador
 * (el POS carga la URL del ticket HTML en un iframe oculto, o la manda a QZ Tray si es silenciosa) o por IP
 * (trae el ticket en ESC/POS para que QZ Tray lo envíe a la impresora). queue() hace lo mismo para los equipos sin
 * QZ Tray, dejando en la cola del puente de impresión lo que va sin diálogo. Las demás acciones responden el ticket en HTML.
 */
class PrintController extends Controller
{
    public function __construct(
        private PosContext $pos,
        private OrderTickets $tickets,
        private EscPosTickets $escpos,
        private PrintQueue $queue,
    ) {}

    /** Comanda de los productos que se acaban de enviar a una mesa. */
    public function tableOrder(Request $request): View
    {
        $data = $request->validate(['table' => 'required|integer', 'ticket' => 'required|integer', 'date' => 'required|date']);
        $table = DiningTable::where('branch_id', $this->pos->branchId())->findOrFail($data['table']);

        return $this->view('pos.tickets.order', $this->tickets->tableOrder($table, (int) $data['ticket'], $data['date'], $this->only($request)));
    }

    /** Comanda de una venta directa. */
    public function saleOrder(Request $request): View
    {
        $data = $request->validate(['sale' => 'required|integer']);
        $sale = Sale::where('branch_id', $this->pos->branchId())->findOrFail($data['sale']);

        return $this->view('pos.tickets.order', $this->tickets->saleOrder($sale, $this->only($request)));
    }

    /** Nota de venta o factura; copy=1 al reimprimir desde el historial. */
    public function receipt(Request $request): View
    {
        $data = $request->validate(['sale' => 'required|integer', 'copy' => 'nullable|boolean']);
        $sale = Sale::where('branch_id', $this->pos->branchId())->findOrFail($data['sale']);

        return $this->view('pos.tickets.receipt', $this->tickets->receipt($sale) + ['copy' => (bool) ($data['copy'] ?? false)]);
    }

    /** Precuenta de una mesa abierta. */
    public function preBill(Request $request): View
    {
        $data = $request->validate(['table' => 'required|integer', 'date' => 'required|date']);
        $table = DiningTable::where('branch_id', $this->pos->branchId())->findOrFail($data['table']);

        return $this->view('pos.tickets.pre-bill', $this->tickets->preBill($table, $data['date']));
    }

    /**
     * Trabajos de impresión de un ticket: uno por comanda que tiene algo que imprimir.
     * Las comandas y precuentas van a sus comandas; notas de venta, facturas y precuentas, a la Caja.
     */
    public function jobs(Request $request): JsonResponse
    {
        $branch = Branch::findOrFail($this->pos->branchId());
        $width = $this->width($branch);

        return PosResponse::ok(array_map(fn (array $ticket) => $this->job($ticket, $width), $this->tickets($request, $branch)));
    }

    /**
     * Para los equipos sin QZ Tray (celulares, tablets): los tickets de las comandas por IP o silenciosas
     * quedan en la cola para que los imprima el puente de impresión de la sucursal; jobs trae los que
     * se imprimen con el diálogo del navegador del propio equipo.
     * Sin puente conectado no se encola nada (bridge false) y jobs trae todos, como /pos/print/jobs.
     */
    public function queue(Request $request): JsonResponse
    {
        $branch = Branch::findOrFail($this->pos->branchId());
        $width = $this->width($branch);
        $tickets = $this->tickets($request, $branch);

        if (! $this->queue->online($branch->id)) {
            return PosResponse::ok(['bridge' => false, 'queued' => [], 'jobs' => array_map(fn (array $ticket) => $this->job($ticket, $width), $tickets)]);
        }

        $queued = [];
        $jobs = [];

        foreach ($tickets as $ticket) {
            /** @var PrintStation $station */
            $station = $ticket['station'];

            if (! $station->isSilent()) {
                $jobs[] = $this->job($ticket, $width);

                continue;
            }

            $payload = $station->isNetwork() ? $ticket['escpos']()->base64() : $ticket['html']();
            $job = $this->queue->push($station, $width, $payload, $request->user()?->id);
            $queued[] = ['id' => $job->id, 'station' => $station->name];
        }

        return PosResponse::ok(['bridge' => true, 'queued' => $queued, 'jobs' => $jobs]);
    }

    /** Cómo le fue a los tickets encolados (ids=1,2), para avisar en el equipo que los mandó. */
    public function queueStatus(Request $request): JsonResponse
    {
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) $request->query('ids')))));

        $jobs = PrintJob::where('branch_id', $this->pos->branchId())->whereKey($ids)->orderBy('id')
            ->get(['id', 'station_name', 'status', 'error']);

        return PosResponse::ok(PosResponse::rows($jobs, ['station_name' => 'station']));
    }

    /**
     * Tickets de la petición: comanda, URL del HTML y cómo armar su ESC/POS y su HTML (sólo si hacen falta).
     *
     * @return list<array{station: PrintStation, url: string, escpos: callable(): EscPos, html: callable(): string}>
     */
    private function tickets(Request $request, Branch $branch): array
    {
        $type = $request->validate(['type' => 'required|in:table-order,sale-order,pre-bill,receipt'])['type'];
        $width = $this->width($branch);
        $html = fn (string $view, array $data) => view($view, $data + ['width' => $width, 'printedAt' => now()])->render();

        if ($type === 'table-order' || $type === 'sale-order') {
            if ($type === 'table-order') {
                $data = $request->validate(['table' => 'required|integer', 'ticket' => 'required|integer', 'date' => 'required|date']);
                $table = DiningTable::where('branch_id', $branch->id)->findOrFail($data['table']);
                $build = fn (?array $only = null) => $this->tickets->tableOrder($table, (int) $data['ticket'], $data['date'], $only);
                $params = ['table' => $table->id, 'ticket' => (int) $data['ticket'], 'date' => $data['date']];
                $route = 'pos.print.table-order';
            } else {
                $data = $request->validate(['sale' => 'required|integer']);
                $sale = Sale::where('branch_id', $branch->id)->findOrFail($data['sale']);
                $build = fn (?array $only = null) => $this->tickets->saleOrder($sale, $only);
                $params = ['sale' => $sale->id];
                $route = 'pos.print.sale-order';
            }

            $order = $build();

            return collect($order['stations'])->map(fn (array $group) => [
                'station' => $group['station'],
                'url' => route($route, $params + ['stations' => $group['station']->id]),
                'escpos' => fn () => $this->escpos->order($order['header'], $group['station']->name, $group['items'], $width),
                'html' => fn () => $html('pos.tickets.order', $build([$group['station']->id])),
            ])->values()->all();
        }

        $station = PrintStation::defaultFor($branch);

        if ($type === 'pre-bill') {
            $data = $request->validate(['table' => 'required|integer', 'date' => 'required|date']);
            $table = DiningTable::where('branch_id', $branch->id)->findOrFail($data['table']);
            $preBill = $this->tickets->preBill($table, $data['date']);
            if ($preBill['items']->isEmpty()) {
                return [];
            }

            return [[
                'station' => $station,
                'url' => route('pos.print.pre-bill', ['table' => $table->id, 'date' => $data['date']]),
                'escpos' => fn () => $this->escpos->preBill($preBill, $width),
                'html' => fn () => $html('pos.tickets.pre-bill', $preBill),
            ]];
        }

        $data = $request->validate(['sale' => 'required|integer', 'copy' => 'nullable|boolean']);
        $sale = Sale::where('branch_id', $branch->id)->findOrFail($data['sale']);
        $copy = (bool) ($data['copy'] ?? false);
        $receipt = $this->tickets->receipt($sale);

        return [[
            'station' => $station,
            'url' => route('pos.print.receipt', ['sale' => $sale->id] + ($copy ? ['copy' => 1] : [])),
            'escpos' => fn () => $this->escpos->receipt($receipt, $copy, $width),
            'html' => fn () => $html('pos.tickets.receipt', $receipt + ['copy' => $copy]),
        ]];
    }

    /** @param  array{station: PrintStation, url: string, escpos: callable(): EscPos}  $ticket */
    private function job(array $ticket, int $width): array
    {
        $station = $ticket['station'];

        return [
            'id' => $station->id,
            'station' => $station->name,
            'mode' => $station->mode,
            'silent' => $station->isSilent(),
            'printer' => (string) $station->printer_name,
            'host' => (string) $station->ip_address,
            'port' => $station->port ?: 9100,
            'width' => $width,
            'url' => $ticket['url'],
            'data' => $station->isNetwork() ? $ticket['escpos']()->base64() : '',
        ];
    }

    /** ?stations=1,2: sólo esas comandas. */
    private function only(Request $request): ?array
    {
        if (! $request->filled('stations')) {
            return null;
        }

        return array_values(array_filter(array_map('intval', explode(',', (string) $request->query('stations')))));
    }

    private function width(Branch $branch): int
    {
        return (int) $branch->paper_width === 58 ? 58 : 80;
    }

    private function view(string $name, array $data): View
    {
        return view($name, $data + ['width' => $this->width(Branch::findOrFail($this->pos->branchId())), 'printedAt' => now()]);
    }
}
