<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\PrintStation;
use App\Services\Printing\EscPosTickets;
use App\Support\PosResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Comandas de cada sucursal: impresoras por el navegador o por IP con QZ Tray. Toda sucursal tiene la comanda
 * Caja (notas de venta, facturas y precuentas), que no se puede eliminar ni desactivar.
 */
class PrintStationController extends Controller
{
    public function index(): View
    {
        $branches = Branch::orderByDesc('is_main')->orderBy('name')->get()
            ->each(fn (Branch $branch) => PrintStation::defaultFor($branch));

        return view('admin.print_stations.index', [
            'branches' => $branches,
            'stations' => PrintStation::withCount('products')->orderByDesc('is_default')->orderBy('name')->get()->groupBy('branch_id'),
        ]);
    }

    public function create(Request $request): View
    {
        $station = new PrintStation(['mode' => 'browser', 'port' => 9100, 'status' => 'ACTIVE', 'branch_id' => $request->integer('branch') ?: null]);

        return $this->form($station);
    }

    public function store(Request $request): RedirectResponse
    {
        $station = new PrintStation;
        $station->fill($this->validated($request, $station))->save();

        return redirect()->route('admin.print_stations.index')->with('ok', "Comanda «{$station->name}» registrada.");
    }

    public function edit(PrintStation $printStation): View
    {
        return $this->form($printStation);
    }

    public function update(Request $request, PrintStation $printStation): RedirectResponse
    {
        $printStation->fill($this->validated($request, $printStation))->save();

        return redirect()->route('admin.print_stations.index')->with('ok', "Comanda «{$printStation->name}» actualizada.");
    }

    public function destroy(PrintStation $printStation): RedirectResponse
    {
        if ($printStation->is_default) {
            return back()->with('error', 'La comanda Caja no se puede eliminar: ahí salen las notas de venta, facturas y precuentas.');
        }

        $printStation->delete();

        return redirect()->route('admin.print_stations.index')->with('ok', "Comanda «{$printStation->name}» eliminada.");
    }

    /**
     * Página de prueba con los datos del formulario (aún sin guardar): HTML para el navegador
     * o, con format=escpos, los bytes ESC/POS para enviar a la IP con QZ Tray.
     */
    public function test(Request $request, EscPosTickets $escpos): View|JsonResponse
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:60'],
            'mode' => ['required', Rule::in(array_keys(PrintStation::MODES))],
            'ip_address' => ['nullable', 'string', 'max:60'],
            'port' => ['nullable', 'integer', 'between:1,65535'],
            'branch_id' => ['nullable', Tenant::exists('branches')],
            'format' => ['nullable', 'in:html,escpos'],
        ]);
        $station = new PrintStation([
            'name' => ($data['name'] ?? '') ?: 'Comanda', 'mode' => $data['mode'],
            'ip_address' => $data['ip_address'] ?? null, 'port' => $data['port'] ?? 9100,
        ]);
        $branch = isset($data['branch_id']) ? Branch::find($data['branch_id']) : null;
        $width = (int) $branch?->paper_width === 58 ? 58 : 80;

        if (($data['format'] ?? 'html') === 'escpos') {
            return PosResponse::ok(['data' => $escpos->test($station, $width)->base64()]);
        }

        return view('admin.print_stations.test', ['station' => $station, 'branch' => $branch, 'width' => $width, 'printedAt' => now()]);
    }

    private function form(PrintStation $station): View
    {
        return view('admin.print_stations.form', [
            'station' => $station,
            'branches' => Branch::where('status', 'ACTIVE')->orWhere('id', $station->branch_id)->orderByDesc('is_main')->orderBy('name')->pluck('name', 'id'),
        ]);
    }

    private function validated(Request $request, PrintStation $station): array
    {
        $branchId = $station->exists ? $station->branch_id : $request->integer('branch_id');
        $network = $request->input('mode') === 'network';

        $data = $request->validate([
            'branch_id' => $station->exists ? ['prohibited'] : ['required', Tenant::exists('branches')],
            'name' => [
                Rule::requiredIf(! $station->is_default), 'nullable', 'string', 'max:60',
                Tenant::unique('print_stations', 'name')->where('branch_id', $branchId)->ignore($station->id),
            ],
            'mode' => ['required', Rule::in(array_keys(PrintStation::MODES))],
            'ip_address' => [Rule::requiredIf($network), 'nullable', 'ip'],
            'port' => [Rule::requiredIf($network), 'nullable', 'integer', 'between:1,65535'],
            'printer_name' => ['nullable', 'string', 'max:120'],
            'silent' => ['boolean'],
            'status' => [$station->is_default ? 'prohibited' : 'required', 'in:ACTIVE,INACTIVE'],
        ], [
            'ip_address.required' => 'Ingrese la IP de la impresora para imprimir por IP.',
            'ip_address.ip' => 'La IP de la impresora no es válida (ejemplo: 192.168.0.200).',
            'branch_id.prohibited' => 'La sucursal de una comanda no se puede cambiar.',
            'status.prohibited' => 'La comanda Caja no se puede desactivar.',
        ], [
            'branch_id' => 'sucursal', 'name' => 'nombre', 'ip_address' => 'IP', 'port' => 'puerto', 'printer_name' => 'impresora',
        ]);

        // La Caja conserva su nombre; sólo cambia cómo imprime
        if ($station->is_default) {
            unset($data['name']);
        } else {
            $data['name'] = trim($data['name']);
        }

        return [
            ...$data,
            'silent' => $request->boolean('silent'),
            'port' => $data['port'] ?? 9100,
            'ip_address' => $network ? $data['ip_address'] : null,
            'printer_name' => $network ? null : (trim((string) ($data['printer_name'] ?? '')) ?: null),
        ];
    }
}
