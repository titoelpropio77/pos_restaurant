<?php

namespace Tests\Feature\Admin;

use App\Models\Branch;
use App\Models\PrintStation;
use App\Models\User;

class PrintStationTest extends AdminTestCase
{
    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = Branch::where('name', 'CASA MATRIZ')->firstOrFail();
    }

    public function test_lists_the_stations_of_each_branch_with_the_default_one(): void
    {
        $this->get(route('admin.print_stations.index'))
            ->assertOk()
            ->assertSee('CASA MATRIZ')
            ->assertSee('Caja')
            ->assertSee('Por defecto')
            ->assertSee('Cocina')
            ->assertSee('Probar');
    }

    public function test_a_branch_without_stations_gets_its_default_one(): void
    {
        PrintStation::where('branch_id', $this->branch->id)->delete();

        $this->get(route('admin.print_stations.index'))->assertOk();

        $this->assertTrue(PrintStation::where('branch_id', $this->branch->id)->where('is_default', true)->where('name', 'Caja')->exists());
    }

    public function test_registers_a_network_station(): void
    {
        $this->post(route('admin.print_stations.store'), [
            'branch_id' => $this->branch->id, 'name' => ' Barra ', 'mode' => 'network',
            'ip_address' => '192.168.0.200', 'port' => 9100, 'printer_name' => 'POS-80', 'silent' => 0, 'status' => 'ACTIVE',
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.print_stations.index'));

        $station = PrintStation::where('name', 'Barra')->sole();
        $this->assertSame([$this->branch->id, 'network', '192.168.0.200', 9100, null, false], [
            $station->branch_id, $station->mode, $station->ip_address, $station->port, $station->printer_name, $station->is_default,
        ]);
        $this->assertTrue($station->isSilent());
    }

    public function test_the_network_mode_requires_a_valid_ip(): void
    {
        $data = ['branch_id' => $this->branch->id, 'name' => 'Barra', 'mode' => 'network', 'port' => 9100, 'status' => 'ACTIVE'];

        $this->post(route('admin.print_stations.store'), $data)->assertSessionHasErrors('ip_address');
        $this->post(route('admin.print_stations.store'), $data + ['ip_address' => '192.168.0'])->assertSessionHasErrors('ip_address');
        $this->assertFalse(PrintStation::where('name', 'Barra')->exists());
    }

    public function test_the_name_is_unique_per_branch(): void
    {
        $this->post(route('admin.print_stations.store'), ['branch_id' => $this->branch->id, 'name' => 'Cocina', 'mode' => 'browser', 'status' => 'ACTIVE'])
            ->assertSessionHasErrors('name');

        $north = Branch::create(['name' => 'NORTE', 'status' => 'ACTIVE']);
        $this->post(route('admin.print_stations.store'), ['branch_id' => $north->id, 'name' => 'Cocina', 'mode' => 'browser', 'status' => 'ACTIVE'])
            ->assertSessionHasNoErrors();
    }

    public function test_the_default_station_keeps_its_name_and_cannot_be_deleted(): void
    {
        $caja = PrintStation::where('branch_id', $this->branch->id)->where('is_default', true)->sole();

        $this->put(route('admin.print_stations.update', $caja), [
            'name' => 'Otra', 'mode' => 'browser', 'silent' => 1, 'printer_name' => 'POS-80', 'ip_address' => '192.168.0.200',
        ])->assertSessionHasNoErrors();

        $caja->refresh();
        $this->assertSame(['Caja', 'browser', true, 'POS-80', null], [$caja->name, $caja->mode, $caja->silent, $caja->printer_name, $caja->ip_address]);

        $this->put(route('admin.print_stations.update', $caja), ['mode' => 'browser', 'status' => 'INACTIVE'])->assertSessionHasErrors('status');

        $this->delete(route('admin.print_stations.destroy', $caja))->assertSessionHas('error');
        $this->assertModelExists($caja);
    }

    public function test_deletes_a_station(): void
    {
        $kitchen = PrintStation::where('name', 'Cocina')->sole();
        $this->assertGreaterThan(0, $kitchen->products()->count());

        $this->delete(route('admin.print_stations.destroy', $kitchen))->assertRedirect(route('admin.print_stations.index'));

        $this->assertModelMissing($kitchen);
    }

    public function test_the_test_page_in_html_and_escpos(): void
    {
        $this->get(route('admin.print_stations.test', ['name' => 'Barra', 'mode' => 'browser', 'branch_id' => $this->branch->id]))
            ->assertOk()->assertSee('PRUEBA')->assertSee('BARRA')->assertSee('data-empty="0"', false);

        $data = $this->getJson(route('admin.print_stations.test', [
            'name' => 'Barra', 'mode' => 'network', 'ip_address' => '192.168.0.200', 'port' => 9100, 'format' => 'escpos',
        ]))->assertOk()->json('result.data');

        $raw = base64_decode($data);
        $this->assertStringContainsString('192.168.0.200:9100', $raw);
        $this->assertStringContainsString('PRUEBA', $raw);
    }

    public function test_the_qz_signature_is_empty_without_certificate(): void
    {
        config(['pos.qz.certificate' => '/no/existe.txt', 'pos.qz.private_key' => '/no/existe.pem']);

        $this->get(route('admin.qz.certificate'))->assertOk()->assertContent('');
        $this->get(route('admin.qz.sign', ['request' => 'hola']))->assertOk()->assertContent('');
    }

    public function test_signs_with_the_configured_key(): void
    {
        $dir = sys_get_temp_dir().'/qz-'.uniqid();
        config(['pos.qz.certificate' => "{$dir}/cert.txt", 'pos.qz.private_key' => "{$dir}/key.pem"]);
        $this->artisan('qz:certificate')->assertSuccessful();

        $certificate = $this->get(route('admin.qz.certificate'))->assertOk()->getContent();
        $signature = $this->get(route('admin.qz.sign', ['request' => 'hola']))->assertOk()->getContent();

        $this->assertStringContainsString('BEGIN CERTIFICATE', $certificate);
        $this->assertSame(1, openssl_verify('hola', base64_decode($signature), openssl_pkey_get_public($certificate), OPENSSL_ALGO_SHA512));

        array_map('unlink', glob("{$dir}/*"));
        rmdir($dir);
    }

    public function test_a_cashier_cannot_manage_stations(): void
    {
        $this->actingAs(User::where('username', 'cajero')->firstOrFail());

        $this->get(route('admin.print_stations.index'))->assertForbidden();
    }
}
