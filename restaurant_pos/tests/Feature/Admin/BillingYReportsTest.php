<?php

namespace Tests\Feature\Admin;

use App\Admin\Reports\Filters;
use App\Admin\Reports\Registry;
use App\Models\BillingAuthorization;
use App\Models\Branch;
use App\Models\InvoiceSequence;
use App\Models\Product;
use App\Models\Sale;
use App\Services\CashRegister\CashSessions;
use App\Services\Sales\RegisterSale;
use App\Support\PosContext;

class BillingYReportsTest extends AdminTestCase
{
    private function sell(string $tax_id = ''): Sale
    {
        $pos = app(PosContext::class);
        $pos->start($this->admin->pointOfSale()->with('branch')->first(), 6.96);
        $product = Product::where('product_name', 'SILPANCHO')->first();
        $cashSessions = app(CashSessions::class);
        $cashSessions->current($this->admin) ?? $cashSessions->open($this->admin, 0, $pos->branchId());

        return app(RegisterSale::class)->run([
            'idProduct' => [$product->id], 'quantity' => [2], 'subTotal' => [70], 'nameProduct' => ['SILPANCHO'],
            'nameCustomer' => $tax_id ? 'JUAN' : 'SIN NOMBRE', 'customerTaxId' => $tax_id, 'totalBs' => 70,
            'paymentMethod' => 'CONTADO', 'shift' => 'NOCHE', 'saleDate' => today()->toDateString(),
        ], $this->admin)['sale'];
    }

    public function test_updates_the_authorization_and_keeps_the_history(): void
    {
        $branch = Branch::first();
        $data = [
            'business_name' => 'EL PORTAL SRL', 'tax_id' => '1020304', 'authorization_number' => '79040011859',
            'auth_key' => 'A3Fs4s$)2cvD(eY667A5C4A2rsdf53kw9654E2B23s24df35F5', 'limit_date' => today()->addMonths(6)->toDateString(),
            'morning_start' => '07:00', 'morning_end' => '15:00', 'folio' => 500, 'real_folio' => 500, 'new' => 1,
        ];

        $this->put(route('admin.billing.update', $branch), $data)->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(2, BillingAuthorization::where('branch_id', $branch->id)->count());
        $this->assertSame('79040011859', BillingAuthorization::currentFor($branch->id)->authorization_number);
        $this->assertSame(500, InvoiceSequence::forSales($branch->id)->folio);

        // La siguiente factura continúa la numeración configurada
        $this->assertSame(501, $this->sell('4189179011')->invoice_number);
    }

    public function test_the_authorization_can_be_deactivated_and_reactivated(): void
    {
        $branch = Branch::first();
        $current = BillingAuthorization::currentFor($branch->id);
        $data = [
            'business_name' => $current->business_name, 'tax_id' => $current->tax_id, 'authorization_number' => $current->authorization_number,
            'auth_key' => $current->auth_key, 'limit_date' => today()->addMonths(6)->toDateString(),
            'morning_start' => '07:00', 'morning_end' => '15:00', 'folio' => 10, 'real_folio' => 10,
        ];

        $this->assertTrue($current->isActive());
        $this->get(route('admin.billing.edit', $branch))->assertOk()->assertSee('name="active"', false);

        $this->put(route('admin.billing.update', $branch), $data + ['active' => 0])->assertSessionHasNoErrors();
        $this->assertFalse($current->fresh()->isActive());
        $this->get(route('admin.billing.index'))->assertSee('Desactivada');
        $this->assertSame('', (string) $this->sell()->control_code);

        $this->put(route('admin.billing.update', $branch), $data + ['active' => 1])->assertSessionHasNoErrors();
        $this->assertTrue($current->fresh()->isActive());
        $this->assertNotSame('', (string) $this->sell()->control_code);
    }

    public function test_rejects_a_key_with_characters_invalid(): void
    {
        $this->put(route('admin.billing.update', Branch::first()), [
            'business_name' => 'X', 'tax_id' => '1', 'authorization_number' => '1', 'auth_key' => 'llave con espacios', 'limit_date' => '2030-01-01',
            'morning_start' => '07:00', 'morning_end' => '15:00', 'folio' => 0, 'real_folio' => 0,
        ])->assertSessionHasErrors('auth_key');
    }

    public function test_all_the_reports_generate_and_export(): void
    {
        $this->sell();
        $this->sell('4189179011');

        foreach (array_keys(Registry::REPORTS) as $slug) {
            $this->get(route('admin.reports.show', $slug))->assertOk();
            $this->get(route('admin.reports.show', [$slug, 'export' => 'csv']))->assertOk();
        }
    }

    public function test_the_book_of_sales_includes_only_invoices(): void
    {
        $this->sell();
        $invoice_ref = $this->sell('4189179011');

        $rows = collect(Registry::get('book-sales')->rows(Filters::from(request())));

        $this->assertCount(1, $rows);
        $this->assertSame($invoice_ref->invoice_number, $rows->first()['invoice_ref']);
        $this->assertEquals(9.1, $rows->first()['debit']);
    }

    public function test_the_ranking_reports_fill_every_column(): void
    {
        $this->sell('4189179011');

        $product = collect(Registry::get('products')->rows(Filters::from(request())))->first();
        $this->assertSame('SILPANCHO', $product['product']);
        $this->assertNotSame('—', $product['category']);
        $this->assertEquals(70, $product['total']);

        $customer = collect(Registry::get('customers')->rows(Filters::from(request())))->first();
        $this->assertSame(1, $customer['purchases']);
        $this->assertSame(today()->toDateString(), substr((string) $customer['last'], 0, 10));
    }

    public function test_the_dashboard_shows_the_amount_of_the_best_sellers(): void
    {
        $this->sell();

        $products = $this->get(route('admin.dashboard'))->assertOk()->viewData('topProducts');

        $this->assertEquals(70, $products->firstWhere('product_name', 'SILPANCHO')->total);
    }

    public function test_the_cash_count_of_panel_matches_with_the_closing_of_pos(): void
    {
        $this->sell();
        $this->sell('4189179011');

        $row = collect(Registry::get('cash_register')->rows(Filters::from(request())))->first();

        $this->assertEquals(140, $row['invoiced']);
        $this->assertEquals(140, $row['balance']);
    }

    public function test_void_a_sale_from_the_panel(): void
    {
        $sale = $this->sell();

        $this->post(route('admin.sales.void', $sale));

        $this->assertSame('INACTIVE', $sale->fresh()->status);
        $this->assertSame('admin', $sale->fresh()->voided_by);
    }
}
