<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\PrintStation;
use App\Models\Sale;
use App\Services\Printing\EscPos;
use App\Services\Printing\EscPosTickets;
use App\Services\Printing\OrderTickets;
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
 * (trae el ticket en ESC/POS para que QZ Tray lo envíe a la impresora). Las demás acciones responden el ticket en HTML.
 */
class PrintController extends Controller
{
    public function __construct(private PosContext $pos, private OrderTickets $tickets, private EscPosTickets $escpos) {}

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
        $type = $request->validate(['type' => 'required|in:table-order,sale-order,pre-bill,receipt'])['type'];
        $branch = Branch::findOrFail($this->pos->branchId());
        $width = $this->width($branch);

        if ($type === 'table-order' || $type === 'sale-order') {
            if ($type === 'table-order') {
                $data = $request->validate(['table' => 'required|integer', 'ticket' => 'required|integer', 'date' => 'required|date']);
                $table = DiningTable::where('branch_id', $branch->id)->findOrFail($data['table']);
                $order = $this->tickets->tableOrder($table, (int) $data['ticket'], $data['date']);
                $params = ['table' => $table->id, 'ticket' => (int) $data['ticket'], 'date' => $data['date']];
                $route = 'pos.print.table-order';
            } else {
                $data = $request->validate(['sale' => 'required|integer']);
                $sale = Sale::where('branch_id', $branch->id)->findOrFail($data['sale']);
                $order = $this->tickets->saleOrder($sale);
                $params = ['sale' => $sale->id];
                $route = 'pos.print.sale-order';
            }

            $jobs = collect($order['stations'])->map(fn (array $group) => $this->job(
                $group['station'],
                $width,
                route($route, $params + ['stations' => $group['station']->id]),
                fn () => $this->escpos->order($order['header'], $group['station']->name, $group['items'], $width),
            ))->values()->all();

            return PosResponse::ok($jobs);
        }

        $station = PrintStation::defaultFor($branch);

        if ($type === 'pre-bill') {
            $data = $request->validate(['table' => 'required|integer', 'date' => 'required|date']);
            $table = DiningTable::where('branch_id', $branch->id)->findOrFail($data['table']);
            $preBill = $this->tickets->preBill($table, $data['date']);
            if ($preBill['items']->isEmpty()) {
                return PosResponse::ok([]);
            }

            return PosResponse::ok([$this->job($station, $width, route('pos.print.pre-bill', ['table' => $table->id, 'date' => $data['date']]),
                fn () => $this->escpos->preBill($preBill, $width))]);
        }

        $data = $request->validate(['sale' => 'required|integer', 'copy' => 'nullable|boolean']);
        $sale = Sale::where('branch_id', $branch->id)->findOrFail($data['sale']);
        $copy = (bool) ($data['copy'] ?? false);

        return PosResponse::ok([$this->job($station, $width, route('pos.print.receipt', ['sale' => $sale->id] + ($copy ? ['copy' => 1] : [])),
            fn () => $this->escpos->receipt($this->tickets->receipt($sale), $copy, $width))]);
    }

    /**
     * @param  callable(): EscPos  $escpos  sólo se arma para las comandas por IP
     */
    private function job(PrintStation $station, int $width, string $url, callable $escpos): array
    {
        return [
            'id' => $station->id,
            'station' => $station->name,
            'mode' => $station->mode,
            'silent' => $station->isSilent(),
            'printer' => (string) $station->printer_name,
            'host' => (string) $station->ip_address,
            'port' => $station->port ?: 9100,
            'width' => $width,
            'url' => $url,
            'data' => $station->isNetwork() ? $escpos()->base64() : '',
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
