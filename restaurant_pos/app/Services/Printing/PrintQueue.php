<?php

namespace App\Services\Printing;

use App\Models\PrintJob;
use App\Models\PrintStation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Cola de impresión de cada sucursal.
 *
 * Los equipos sin QZ Tray (celulares, tablets) no pueden llegar a las impresoras de la red: dejan aquí los
 * tickets de las comandas por IP o silenciosas y la computadora con el puente de impresión abierto
 * (/pos/print-bridge, con QZ Tray) los toma, los imprime y avisa cómo le fue.
 *
 * El puente se reporta en cada consulta; si deja de hacerlo por ONLINE_SECONDS se considera desconectado y
 * los equipos imprimen por el navegador. Lo que nadie tome en EXPIRES_MINUTES vence y ya no se imprime,
 * para no sacar en cocina un pedido viejo cuando el puente vuelva.
 */
class PrintQueue
{
    public const ONLINE_SECONDS = 15;

    public const EXPIRES_MINUTES = 10;

    /** Lo que se toma de una vez. */
    private const BATCH = 10;

    /** Días que se guardan los trabajos terminados. */
    private const KEEP_DAYS = 2;

    public function online(int $branchId): bool
    {
        return Cache::has($this->key($branchId));
    }

    public function heartbeat(int $branchId): void
    {
        Cache::put($this->key($branchId), now()->timestamp, self::ONLINE_SECONDS);
    }

    /**
     * Deja un ticket en la cola de la sucursal de la comanda.
     *
     * @param  string  $payload  ESC/POS en base64 (por IP) o el HTML del ticket (silenciosa)
     */
    public function push(PrintStation $station, int $width, string $payload, ?int $userId): PrintJob
    {
        return PrintJob::create([
            'branch_id' => $station->branch_id,
            'print_station_id' => $station->id,
            'user_id' => $userId,
            'station_name' => $station->name,
            'mode' => $station->isNetwork() ? 'network' : 'silent',
            'host' => $station->isNetwork() ? $station->ip_address : null,
            'port' => $station->isNetwork() ? ($station->port ?: 9100) : null,
            'printer_name' => $station->isNetwork() ? null : $station->printer_name,
            'width' => $width,
            'payload' => $payload,
            'status' => PrintJob::PENDING,
        ]);
    }

    /**
     * Toma los pendientes de la sucursal para imprimirlos. Con dos puentes abiertos cada uno toma
     * trabajos distintos (SKIP LOCKED): ningún ticket sale dos veces.
     *
     * @return Collection<int, PrintJob>
     */
    public function claim(int $branchId): Collection
    {
        $this->heartbeat($branchId);
        $this->expire($branchId);

        return DB::transaction(function () use ($branchId) {
            $jobs = PrintJob::where('branch_id', $branchId)
                ->where('status', PrintJob::PENDING)
                ->orderBy('id')
                ->limit(self::BATCH)
                ->lock('FOR UPDATE SKIP LOCKED')
                ->get();

            if ($jobs->isNotEmpty()) {
                PrintJob::whereKey($jobs->modelKeys())->update(['status' => PrintJob::PRINTING, 'claimed_at' => now()]);
            }

            return $jobs;
        });
    }

    /** El puente avisa si pudo imprimir. */
    public function finish(PrintJob $job, bool $printed, ?string $error): void
    {
        if ($job->status !== PrintJob::PRINTING) {
            return;
        }

        $job->update($printed
            ? ['status' => PrintJob::DONE, 'printed_at' => now(), 'error' => null]
            : ['status' => PrintJob::FAILED, 'error' => mb_substr((string) ($error ?: 'error desconocido'), 0, 255)]);
    }

    private function expire(int $branchId): void
    {
        PrintJob::where('branch_id', $branchId)
            ->where('status', PrintJob::PENDING)
            ->where('created_at', '<', now()->subMinutes(self::EXPIRES_MINUTES))
            ->update(['status' => PrintJob::EXPIRED, 'error' => 'Venció sin imprimirse']);

        PrintJob::where('branch_id', $branchId)
            ->whereIn('status', [PrintJob::DONE, PrintJob::FAILED, PrintJob::EXPIRED])
            ->where('created_at', '<', now()->subDays(self::KEEP_DAYS))
            ->delete();
    }

    private function key(int $branchId): string
    {
        return "print-bridge:{$branchId}";
    }
}
