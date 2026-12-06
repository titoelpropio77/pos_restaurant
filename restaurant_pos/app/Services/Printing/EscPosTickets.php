<?php

namespace App\Services\Printing;

use App\Models\PrintStation;
use Illuminate\Support\Carbon;

/**
 * Los mismos tickets de resources/views/pos/tickets en ESC/POS, para las comandas que imprimen por IP.
 * Reciben los datos que arma OrderTickets.
 */
class EscPosTickets
{
    /** Comanda de una estación: sin precios y en letra grande para leerla de lejos. */
    public function order(array $header, string $station, iterable $items, int $width): EscPos
    {
        $p = new EscPos($width);
        $p->align('center')->inverse()->bold()->size(2, 1)->line(' '.mb_strtoupper($station).' ')->inverse(false)->size();
        if ($header['additional']) {
            $p->line('*** ADICIONAL ***');
        }
        $p->size(2, 2)->wrap($header['title'], 2);
        if ($header['subtitle']) {
            $p->size(1, 2)->wrap($header['subtitle']);
        }
        $p->size()->bold(false)->align('left')->rule();
        if ($header['number']) {
            $p->line($header['number']);
        }
        if ($header['waiter']) {
            $p->line('Mesero: '.$header['waiter']);
        }
        $p->line(Carbon::parse($header['date'])->format('d/m/Y').' '.$header['time'].($header['user'] ? ' - '.$header['user'] : ''))
            ->rule('=');

        $p->bold()->size(1, 2);
        foreach ($items as $item) {
            $p->item(self::quantity($item['quantity']), $item['name']);
            if (filled($item['note'])) {
                $p->size()->item('', '-> '.mb_strtoupper($item['note']))->size(1, 2);
            }
        }
        $p->size()->bold(false)->rule('=')->align('center')->line('Impreso '.now()->format('H:i'));

        return $p->cut();
    }

    /** Precuenta de una mesa. */
    public function preBill(array $data, int $width): EscPos
    {
        $p = new EscPos($width);
        $this->business($p, $data['business']);
        $p->inverse()->bold()->line(' PRECUENTA ')->inverse(false)
            ->size(2, 2)->wrap($data['table'], 2)->size();
        if ($data['customer']) {
            $p->line($data['customer']);
        }
        $p->bold(false)->align('left')->rule();
        if ($data['waiter']) {
            $p->line('Mesero: '.$data['waiter']);
        }
        if ($data['people']) {
            $p->line('Personas: '.$data['people']);
        }
        $p->line(Carbon::parse($data['date'])->format('d/m/Y').' '.now()->format('H:i'))->rule('=');
        $this->items($p, $data['items']);
        $p->rule('=')->bold()->size(1, 2)->columnsLine('TOTAL Bs', number_format($data['total'], 2))->size()->bold(false)
            ->rule()->align('center')->bold()->line('NO VALIDO COMO FACTURA')->bold(false)->line('Gracias por su preferencia');

        return $p->cut();
    }

    /** Nota de venta o factura. */
    public function receipt(array $data, bool $copy, int $width): EscPos
    {
        $business = $data['business'];
        $fiscal = $data['fiscal'];

        $p = new EscPos($width);
        $this->business($p, $business, true);
        $p->inverse()->bold()->line(' '.$data['title'].' ')->inverse(false);
        if ($copy) {
            $p->line('*** COPIA ***');
        }
        if ($data['voided']) {
            $p->size(2, 2)->line('ANULADA')->size();
        }
        $p->bold(false);
        if ($fiscal) {
            $p->align('left');
            if ($business['tax_id']) {
                $p->columnsLine('NIT', (string) $business['tax_id']);
            }
            $p->columnsLine('Factura N°', (string) $fiscal['number'])
                ->columnsLine('Autorización', (string) $fiscal['authorization']);
        } else {
            $p->bold()->size(1, 2)->line('N° '.$data['number'])->size()->bold(false)->align('left');
        }
        $p->rule()
            ->line('Fecha: '.$data['date'].' '.$data['time'])
            ->line('Orden: '.$data['order'].($data['service'] ? ' - '.$data['service'] : ''));
        if ($data['customer'] || $data['customer_tax_id'] || $fiscal) {
            $p->wrap('Cliente: '.($data['customer'] ?? 'SIN NOMBRE'));
        }
        if ($data['customer_tax_id'] || $fiscal) {
            $p->line('NIT/CI: '.($data['customer_tax_id'] ?? '0'));
        }
        $p->rule('=');
        $this->items($p, $data['items']);
        $p->rule('=')
            ->bold()->size(1, 2)->columnsLine('TOTAL Bs', number_format($data['total'], 2))->size()->bold(false)
            ->wrap('Son: '.$data['words'])
            ->rule()
            ->columnsLine('Forma de pago', (string) $data['payment']);
        if ($data['paid'] > 0) {
            $p->columnsLine('Recibido Bs', number_format($data['paid'], 2))
                ->columnsLine('Cambio Bs', number_format($data['change'], 2));
        }
        $p->rule();

        if ($fiscal) {
            $p->wrap('Código de control: '.$fiscal['control_code']);
            if ($fiscal['limit_date']) {
                $p->line('Fecha límite de emisión: '.$fiscal['limit_date']);
            }
            $p->align('center')->feed()->qr($fiscal['qr_text'], $width === 58 ? 5 : 6);
            foreach ($business['legends'] as $legend) {
                $p->wrap($legend);
            }
        } else {
            $p->align('center')->line('Este documento no es una factura');
        }
        $p->align('center')->wrap('Atendido por '.$data['user'].' - Gracias por su preferencia');

        return $p->cut();
    }

    /** Página de prueba de una comanda. */
    public function test(PrintStation $station, int $width): EscPos
    {
        $p = new EscPos($width);
        $p->align('center')->inverse()->bold()->size(2, 1)->line(' PRUEBA ')->inverse(false)->size()
            ->size(2, 2)->wrap(mb_strtoupper($station->name), 2)->size()->bold(false)
            ->rule()
            ->align('left')
            ->line('Modo: '.(PrintStation::MODES[$station->mode] ?? $station->mode));
        if ($station->isNetwork()) {
            $p->line('Impresora: '.$station->ip_address.':'.$station->port);
        }
        $p->line('Papel: '.$width.' mm ('.$p->columns().' caracteres)')
            ->line('Fecha: '.now()->format('d/m/Y H:i'))
            ->rule()
            ->line('Acentos: áéíóú ÁÉÍÓÚ ñ Ñ ¿? ¡!')
            ->bold()->line('Negrita')->bold(false)
            ->size(2, 2)->line('Grande')->size()
            ->rule('=')
            ->align('center')->line('Si lee esto, la comanda imprime bien.');

        return $p->cut();
    }

    private function business(EscPos $p, array $business, bool $withOwner = false): void
    {
        $p->align('center')->bold()->size(1, 2)->wrap((string) $business['name'])->size()->bold(false);
        if ($withOwner && $business['owner']) {
            $p->wrap('De: '.$business['owner']);
        }
        $p->wrap((string) $business['branch']);
        if ($business['address']) {
            $p->wrap($business['address']);
        }
        if ($business['phone']) {
            $p->line('Tel. '.$business['phone']);
        }
        if ($withOwner && $business['city']) {
            $p->wrap($business['city']);
        }
        $p->rule();
    }

    private function items(EscPos $p, iterable $items): void
    {
        foreach ($items as $item) {
            $p->item(self::quantity($item['quantity']), $item['name'], number_format($item['subtotal'], 2));
            if ($item['quantity'] != 1) {
                $p->line('   a '.number_format($item['price'], 2).' c/u');
            }
        }
    }

    private static function quantity(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 2, '.', ''), '0'), '.');
    }
}
