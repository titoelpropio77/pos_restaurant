<?php

namespace Tests\Feature\Pos;

use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\PrintJob;
use App\Models\PrintStation;
use App\Models\PrintStationProduct;
use App\Models\Product;
use App\Models\Staff;
use App\Services\Printing\PrintQueue;
use Illuminate\Testing\TestResponse;

/**
 * Cola de impresión: celulares y tablets encolan las comandas sin diálogo y el puente de impresión
 * (la computadora con QZ Tray) las imprime. En los datos demo sólo los PLATOS van a Cocina.
 */
class PrintQueueTest extends PosTestCase
{
    private DiningTable $table;

    private PrintStation $kitchen;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log_in();
        $this->table = DiningTable::orderBy('id')->firstOrFail();
        $this->kitchen = PrintStation::where('branch_id', $this->table->branch_id)->where('name', 'Cocina')->sole();
        $this->kitchen->update(['mode' => 'network', 'ip_address' => '192.168.0.200', 'port' => 9100]);
    }

    private function open(array $products): int
    {
        $ids = Product::whereIn('product_name', array_keys($products))->pluck('id', 'product_name');

        return $this->ajax('post', 'pos.diningTables.open', [
            'idTable' => $this->table->id,
            'idProduct' => array_map(fn ($n) => $ids[$n], array_keys($products)),
            'quantity' => array_values($products),
            'saleDate' => today()->toDateString(),
            'idWaiter' => Staff::first()->id,
            'waiters_no_code' => 'waiters_no_code',
            'note' => array_fill(0, count($products), ''),
            'shift' => 'NOCHE',
            'qtyCustomer' => '2',
            'dining_room' => 'no_dining_room',
        ])->assertJsonPath('error', '')->json('result');
    }

    private function queue(int $ticket): array
    {
        return $this->ajax('post', 'pos.print.queue', ['type' => 'table-order', 'table' => $this->table->id, 'ticket' => $ticket, 'date' => today()->toDateString()])
            ->assertJsonPath('error', '')->json('result');
    }

    private function claim(): array
    {
        return $this->ajax('post', 'pos.print-bridge.claim')->assertJsonPath('error', '')->json('result');
    }

    private function finish(int $job, array $data): TestResponse
    {
        return $this->postJson(route('pos.print-bridge.finish', ['printJob' => $job]), $data, ['X-Requested-With' => 'XMLHttpRequest']);
    }

    private function bridgeOnline(): void
    {
        app(PrintQueue::class)->heartbeat($this->table->branch_id);
    }

    public function test_without_bridge_nothing_is_queued_and_the_device_prints_by_the_browser(): void
    {
        $result = $this->queue($this->open(['SILPANCHO' => 1]));

        $this->assertFalse($result['bridge']);
        $this->assertSame([], $result['queued']);
        $this->assertSame(['Cocina'], array_column($result['jobs'], 'station'));
        $this->assertSame(0, PrintJob::count());
    }

    public function test_with_bridge_the_silent_stations_are_queued_and_the_dialog_ones_stay_on_the_device(): void
    {
        $flan = Product::where('product_name', 'FLAN')->value('id');
        $bar = PrintStation::create(['branch_id' => $this->table->branch_id, 'name' => 'Barra', 'mode' => 'browser']);
        PrintStationProduct::create(['print_station_id' => $bar->id, 'product_id' => $flan]);
        $this->bridgeOnline();

        $result = $this->queue($this->open(['SILPANCHO' => 1, 'FLAN' => 1]));

        $this->assertTrue($result['bridge']);
        $this->assertSame(['Cocina'], array_column($result['queued'], 'station'));
        $this->assertSame(['Barra'], array_column($result['jobs'], 'station'));

        $job = PrintJob::sole();
        $this->assertSame(['network', '192.168.0.200', 9100, 'pending'], [$job->mode, $job->host, $job->port, $job->status]);
        $raw = base64_decode($job->payload);
        $this->assertStringContainsString('SILPANCHO', $raw);
        $this->assertStringNotContainsString('FLAN', $raw);
    }

    public function test_a_silent_browser_station_is_queued_with_its_html(): void
    {
        $this->kitchen->update(['mode' => 'browser', 'silent' => true, 'printer_name' => 'EPSON TM-T20']);
        $this->bridgeOnline();

        $this->queue($this->open(['SILPANCHO' => 1]));

        $job = PrintJob::sole();
        $this->assertSame(['silent', 'EPSON TM-T20'], [$job->mode, $job->printer_name]);
        $this->assertStringContainsString('data-empty="0"', $job->payload);
        $this->assertStringContainsString('SILPANCHO', $job->payload);
    }

    public function test_the_bridge_prints_each_job_once_and_the_device_sees_the_result(): void
    {
        $this->bridgeOnline();
        $queued = $this->queue($this->open(['SILPANCHO' => 1]))['queued'];

        [$job] = $this->claim();
        $this->assertSame(['Cocina', 'network', '192.168.0.200'], [$job['station'], $job['mode'], $job['host']]);
        $this->assertStringContainsString('SILPANCHO', base64_decode($job['data']));
        $this->assertSame([], $this->claim());

        $this->finish($job['id'], ['printed' => true])->assertJsonPath('error', '');

        $this->ajax('get', 'pos.print.queue.status', ['ids' => (string) $queued[0]['id']])
            ->assertJsonPath('result.0.status', 'done')
            ->assertJsonPath('result.0.station', 'Cocina');
    }

    public function test_the_bridge_reports_a_failure(): void
    {
        $this->bridgeOnline();
        $this->queue($this->open(['SILPANCHO' => 1]));
        [$job] = $this->claim();

        $this->finish($job['id'], ['printed' => false, 'error' => 'Connection refused']);

        $this->assertSame(['failed', 'Connection refused'], [PrintJob::sole()->status, PrintJob::sole()->error]);
    }

    public function test_claiming_marks_the_bridge_online(): void
    {
        $this->assertFalse(app(PrintQueue::class)->online($this->table->branch_id));

        $this->claim();

        $this->assertTrue(app(PrintQueue::class)->online($this->table->branch_id));
    }

    public function test_old_jobs_expire_instead_of_printing_late(): void
    {
        $this->bridgeOnline();
        $this->queue($this->open(['SILPANCHO' => 1]));
        PrintJob::query()->update(['created_at' => now()->subMinutes(PrintQueue::EXPIRES_MINUTES + 1)]);

        $this->assertSame([], $this->claim());
        $this->assertSame('expired', PrintJob::sole()->status);
    }

    public function test_the_bridge_only_takes_jobs_of_its_branch(): void
    {
        $other = Branch::create(['name' => 'NORTE', 'status' => 'ACTIVE']);
        $station = PrintStation::create(['branch_id' => $other->id, 'name' => 'Cocina', 'mode' => 'network', 'ip_address' => '10.0.0.5']);
        $job = app(PrintQueue::class)->push($station, 80, base64_encode('x'), null);

        $this->assertSame([], $this->claim());
        $this->finish($job->id, ['printed' => true])->assertNotFound();
        $this->ajax('get', 'pos.print.queue.status', ['ids' => (string) $job->id])->assertJsonPath('result', []);
    }

    public function test_the_bridge_page_opens(): void
    {
        $this->get(route('pos.print-bridge.index'))
            ->assertOk()
            ->assertSee('Puente de impresión')
            ->assertSee('print-bridge.js');
    }
}
