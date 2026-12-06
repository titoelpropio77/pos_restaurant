<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Models\PrintJob;
use App\Services\Printing\PrintQueue;
use App\Support\PosContext;
use App\Support\PosResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Puente de impresión: una página que queda abierta en la computadora de la sucursal que tiene QZ Tray.
 * Consulta la cola cada pocos segundos, imprime lo que mandaron los celulares y tablets y avisa el resultado.
 */
class PrintBridgeController extends Controller
{
    public function __construct(private PosContext $pos, private PrintQueue $queue) {}

    public function index(): View
    {
        return view('pos.print-bridge', [
            'branch' => $this->pos->branchName(),
            'routes' => [
                'claim' => route('pos.print-bridge.claim', absolute: false),
                'finish' => route('pos.print-bridge.finish', ['printJob' => '__ID__'], absolute: false),
                'qzCertificate' => route('pos.qz.certificate', absolute: false),
                'qzSign' => route('pos.qz.sign', absolute: false),
            ],
            'pollSeconds' => 2,
        ]);
    }

    /** Toma los tickets pendientes de la sucursal (y deja constancia de que el puente sigue conectado). */
    public function claim(): JsonResponse
    {
        $jobs = $this->queue->claim($this->pos->branchId())->map(fn (PrintJob $job) => [
            'id' => $job->id,
            'station' => $job->station_name,
            'mode' => $job->mode === 'network' ? 'network' : 'browser',
            'silent' => true,
            'printer' => (string) $job->printer_name,
            'host' => (string) $job->host,
            'port' => $job->port ?: 9100,
            'width' => $job->width,
            'data' => $job->mode === 'network' ? $job->payload : '',
            'html' => $job->mode === 'network' ? '' : $job->payload,
            'created_at' => $job->created_at->format('H:i:s'),
        ]);

        return PosResponse::ok($jobs->values()->all());
    }

    public function finish(Request $request, PrintJob $printJob): JsonResponse
    {
        abort_unless($printJob->branch_id === $this->pos->branchId(), 404);
        $data = $request->validate(['printed' => 'required|boolean', 'error' => 'nullable|string|max:1000']);

        $this->queue->finish($printJob, (bool) $data['printed'], $data['error'] ?? null);

        return PosResponse::ok();
    }
}
