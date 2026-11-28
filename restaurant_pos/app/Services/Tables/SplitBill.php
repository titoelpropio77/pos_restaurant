<?php

namespace App\Services\Tables;

use App\Exceptions\PosException;
use App\Models\DiningTable;
use App\Models\TableOrder;
use App\Models\User;
use App\Services\Sales\RegisterSale;
use App\Support\PosContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cuenta compartida: la mesa se cobra en partes, cada una como una venta propia
 * (nombre, NIT y forma de pago distintos).
 *
 * - Partes iguales ("equal"): la parte se lleva 1/m de cada ítem pendiente, siendo m las
 *   partes que faltan cobrar; la última se lleva todo lo que queda, así no se pierden centavos.
 * - Por ítems ("items"): la parte se lleva las cantidades elegidas de cada ítem.
 *
 * Todo trabaja a 2 decimales, igual que la base de datos: la cantidad se reparte en centésimas
 * y el monto en centavos, por separado y con aritmética entera. Como 0.5 entre 4 (0.125) no cabe
 * en 2 decimales, el saldo en Bs de cada ítem se guarda en table_orders.pending_amount.
 *
 * Las partes y lo ya cobrado se guardan en dining_tables.split_state, así el cobro continúa
 * aunque se cierre el modal. Cuando ya no queda nada pendiente, la mesa se cierra y queda libre.
 */
class SplitBill
{
    public function __construct(private RegisterSale $registerSale, private PosContext $pos) {}

    /**
     * Ítems y total de la próxima parte, sin cobrar nada.
     *
     * @return array{lines: list<array{id: int, product_code: int, product_name: string, note: string, quantity: float, price: float, subtotal: float}>, total: float, pending: float, parts: int, paid: list<array>}
     */
    public function preview(DiningTable $diningTable, array $data): array
    {
        $items = $this->pendingItems($diningTable, $data['saleDate']);
        [$parts, $paid] = $this->state($diningTable, $data);
        $lines = $this->lines($items, $data, $parts - count($paid));

        return [
            'lines' => $lines,
            'total' => $this->sum($lines),
            'pending' => $this->pending($items),
            'parts' => $parts,
            'paid' => $paid,
        ];
    }

    /**
     * Cobra una parte: registra la venta, descuenta lo cobrado de la mesa y la libera si ya no queda saldo.
     *
     * @return array{sale_id: int, total: float, change: float, pending: float, closed: bool}
     */
    public function charge(DiningTable $diningTable, array $data, User $user): array
    {
        return DB::transaction(function () use ($diningTable, $data, $user) {
            $diningTable = DiningTable::lockForUpdate()->findOrFail($diningTable->id);
            $date = $data['saleDate'];
            $items = $this->pendingItems($diningTable, $date, lock: true);
            [$parts, $paid] = $this->state($diningTable, $data);
            $lines = $this->lines($items, $data, $parts - count($paid));
            $total = $this->sum($lines);

            if ($total <= 0) {
                throw new PosException('LA PARTE NO TIENE PRODUCTOS PARA COBRAR');
            }

            if ($data['paymentMethod'] === 'CREDITO' && in_array($data['nameCustomer'], ['', 'SIN NOMBRE'], true)) {
                throw new PosException('EL CAMPO NOMBRE DE CLIENTE NO DEBE ESTAR VACIO');
            }

            $received = ($data['received'] ?? '') === '' ? $total : round((float) $data['received'], 2);
            if ($data['paymentMethod'] === 'CONTADO' && $received < $total) {
                throw new PosException('EL MONTO RECIBIDO ES MENOR AL TOTAL DE LA PARTE');
            }
            $change = $data['paymentMethod'] === 'CONTADO' ? round($received - $total, 2) : 0.0;

            $exchangeRate = (float) $this->pos->exchangeRate() ?: 1;
            $result = $this->registerSale->run([
                'saleDate' => $date,
                'nameCustomer' => $data['nameCustomer'] ?: 'SIN NOMBRE',
                'customerTaxId' => $data['customerTaxId'] ?? '',
                'paymentMethod' => $data['paymentMethod'],
                'exitProduct' => mb_substr('MESA:'.$diningTable->table_number, 0, 20),
                'shift' => (string) ($items->first()?->shift ?? ''),
                'totalBs' => $total,
                'totalUsd' => round($total / $exchangeRate, 2),
                'totalInvoiceBs' => $data['paymentMethod'] === 'CONTADO' ? $received : $total,
                'changeBs' => $change,
                'changeUsd' => round($change / $exchangeRate, 2),
                'idProduct' => array_column($lines, 'product_code'),
                'quantity' => array_column($lines, 'quantity'),
                'price' => array_column($lines, 'price'),
                'subTotal' => array_column($lines, 'subtotal'),
                'nameProduct' => array_column($lines, 'product_name'),
                'note' => array_column($lines, 'note'),
            ], $user);

            foreach ($lines as $line) {
                $item = $items->firstWhere('id', $line['id']);
                $item->update([
                    'quantity' => ($this->hundredths($item->quantity) - $this->hundredths($line['quantity'])) / 100,
                    'pending_amount' => ($item->pendingCents() - (int) round($line['subtotal'] * 100)) / 100,
                ]);
            }

            $pending = $this->pending($items);
            $closed = $items->every(fn (TableOrder $item) => (float) $item->quantity <= 0);

            if ($closed) {
                TableOrder::where('dining_table_id', $diningTable->id)->pending()->where('sale_date', $date)
                    ->update(['closed' => 'A', 'deleted_flag' => 'S']);
                $diningTable->release();
            } else {
                $paid[] = [
                    'sale_id' => $result['sale']->id,
                    'name' => $data['nameCustomer'] ?: 'SIN NOMBRE',
                    'tax_id' => $data['customerTaxId'] ?? '',
                    'method' => $data['paymentMethod'],
                    'total' => $total,
                ];
                $diningTable->update(['split_state' => ['parts' => max($parts, count($paid) + 1), 'paid' => $paid]]);
            }

            return ['sale_id' => $result['sale']->id, 'total' => $total, 'change' => $change, 'pending' => $pending, 'closed' => $closed];
        });
    }

    /**
     * Ítems pendientes de la mesa en la fecha de venta.
     *
     * @return Collection<int, TableOrder>
     */
    private function pendingItems(DiningTable $diningTable, string $date, bool $lock = false): Collection
    {
        $query = TableOrder::where('dining_table_id', $diningTable->id)
            ->pending()
            ->where('quantity', '>', 0)
            ->where('sale_date', $date)
            ->orderBy('id');

        $items = ($lock ? $query->lockForUpdate() : $query)->get();

        if ($items->isEmpty()) {
            throw new PosException('LA MESA NO TIENE PRODUCTOS PENDIENTES DE COBRO');
        }
        if ($items->contains(fn (TableOrder $item) => $item->timed === 'T')) {
            throw new PosException('LA CUENTA COMPARTIDA NO ADMITE PRODUCTOS POR TIEMPO');
        }

        return $items;
    }

    /**
     * Partes en que se divide la mesa y partes ya cobradas. Las partes pedidas nunca bajan
     * de las cobradas más la que se está por cobrar.
     *
     * @return array{0: int, 1: list<array>}
     */
    private function state(DiningTable $diningTable, array $data): array
    {
        $paid = $diningTable->split_state['paid'] ?? [];
        $parts = (int) ($data['parts'] ?? 0) ?: (int) ($diningTable->split_state['parts'] ?? 0) ?: (int) ($data['defaultParts'] ?? 0) ?: 2;

        return [min(50, max($parts, count($paid) + 1)), $paid];
    }

    private function lines(Collection $items, array $data, int $remainingParts): array
    {
        $lines = [];

        if ($data['mode'] === 'equal') {
            $remainingParts = max(1, $remainingParts);
            foreach ($items as $item) {
                $available = $this->hundredths($item->quantity);
                $cents = $item->pendingCents();
                $quantity = $this->share($available, $remainingParts);
                // La parte que se lleva todo lo que queda del ítem se lleva también todo su saldo
                $amount = $quantity >= $available ? $cents : $this->share($cents, $remainingParts);
                if ($quantity > 0) {
                    $lines[] = $this->line($item, $quantity, $amount);
                }
            }

            return $lines;
        }

        foreach ($data['items'] ?? [] as $chosen) {
            $quantity = $this->hundredths($chosen['quantity'] ?? 0);
            if ($quantity <= 0) {
                continue;
            }

            $item = $items->firstWhere('id', (int) $chosen['id']);
            if (! $item) {
                throw new PosException('UNO DE LOS PRODUCTOS YA NO ESTÁ PENDIENTE EN LA MESA');
            }
            $available = $this->hundredths($item->quantity);
            if ($quantity > $available) {
                throw new PosException("NO EXISTE ESA CANTIDAD DE {$item->product_name} EN LA MESA");
            }

            $cents = $item->pendingCents();
            $amount = $quantity === $available ? $cents : intdiv(2 * $cents * $quantity + $available, 2 * $available);
            $lines[] = $this->line($item, $quantity, $amount);
        }

        return $lines;
    }

    /**
     * 1/m de un valor entero (centésimas o centavos), redondeado al entero más cercano.
     */
    private function share(int $value, int $parts): int
    {
        return $parts <= 1 ? $value : intdiv(2 * $value + $parts, 2 * $parts);
    }

    private function hundredths(mixed $quantity): int
    {
        return (int) round((float) $quantity * 100);
    }

    /**
     * @param  int  $quantity  en centésimas
     * @param  int  $amount  en centavos
     */
    private function line(TableOrder $item, int $quantity, int $amount): array
    {
        return [
            'id' => $item->id,
            'product_code' => (int) $item->product_code,
            'product_name' => (string) $item->product_name,
            'note' => (string) ($item->note ?? ''),
            'quantity' => $quantity / 100,
            'price' => (float) $item->sale_price,
            'subtotal' => $amount / 100,
        ];
    }

    private function pending(Collection $items): float
    {
        return $items->sum(fn (TableOrder $item) => $item->pendingCents()) / 100;
    }

    private function sum(array $lines): float
    {
        return round(array_sum(array_column($lines, 'subtotal')), 2);
    }
}
