<?php

namespace Tests\Feature\Admin;

use App\Admin\Catalogs;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DiningTable;
use App\Models\InvoiceSequence;
use App\Models\Supply;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class CatalogTest extends AdminTestCase
{
    public function test_creates_and_edits_a_category(): void
    {
        $this->post(route('admin.catalogs.store', 'categories'), ['group_name' => 'SOPAS', 'color' => '#ff0000', 'order_number' => 5, 'status' => 'ACTIVE'])
            ->assertRedirect(route('admin.catalogs.index', 'categories'));

        $category = Category::where('group_name', 'SOPAS')->firstOrFail();
        $this->assertSame((string) $category->id, $category->group_code);

        $this->put(route('admin.catalogs.update', ['categories', $category->id]), ['group_name' => 'SOPAS Y CALDOS', 'order_number' => 1, 'status' => 'ACTIVE']);
        $this->assertSame('SOPAS Y CALDOS', $category->fresh()->group_name);
    }

    public function test_validates_the_fields(): void
    {
        $this->post(route('admin.catalogs.store', 'dining_tables'), ['table_number' => '', 'status' => 'ACTIVE'])
            ->assertSessionHasErrors(['table_number', 'branch_id']);
    }

    public function test_give_of_deactivation_a_table_the_hides_of_pos(): void
    {
        $diningTable = DiningTable::first();

        $this->delete(route('admin.catalogs.destroy', ['dining_tables', $diningTable->id]));

        $this->assertSame('DELETED', $diningTable->fresh()->status);
        $this->get(route('admin.catalogs.index', 'dining_tables'))->assertDontSee('DELETED');
    }

    public function test_a_branch_new_receives_its_sequence(): void
    {
        $this->post(route('admin.catalogs.store', 'branches'), ['name' => 'SUCURSAL NORTE', 'paper_width' => 80, 'status' => 'ACTIVE']);

        $branch = Branch::where('name', 'SUCURSAL NORTE')->firstOrFail();
        $this->assertNotNull(InvoiceSequence::forSales($branch->id));
    }

    public function test_creates_a_customer(): void
    {
        $this->post(route('admin.catalogs.store', 'customers'), ['customer_name' => 'ANA ROJAS', 'customer_tax_id' => '123456'])
            ->assertRedirect(route('admin.catalogs.index', 'customers'))
            ->assertSessionHasNoErrors();

        $this->assertSame('123456', Customer::where('customer_name', 'ANA ROJAS')->firstOrFail()->customer_tax_id);
    }

    public function test_texts_agree_with_the_gender_of_the_catalog(): void
    {
        $this->get(route('admin.catalogs.index', 'customers'))->assertSee('Nuevo cliente');
        $this->get(route('admin.catalogs.create', 'customers'))->assertSee('Nuevo cliente');
        $this->get(route('admin.catalogs.index', 'dining_tables'))->assertSee('Nueva mesa');
        $this->get(route('admin.catalogs.create', 'dining_tables'))->assertSee('Nueva mesa');

        $this->post(route('admin.catalogs.store', 'branches'), ['name' => 'SUCURSAL SUR', 'paper_width' => 58, 'status' => 'ACTIVE'])
            ->assertSessionHas('ok', 'Sucursal registrada correctamente.');
        $this->post(route('admin.catalogs.store', 'customers'), ['customer_name' => 'ANA ROJAS'])
            ->assertSessionHas('ok', 'Cliente registrado correctamente.');
    }

    public function test_all_catalogs_render_their_screens(): void
    {
        foreach (array_keys(Catalogs::all()) as $slug) {
            $this->get(route('admin.catalogs.index', $slug))->assertOk();
            $this->get(route('admin.catalogs.create', $slug))->assertOk();

            $def = Catalogs::get($slug);
            $record = $def['model']::query()->first();
            if ($record) {
                $this->get(route('admin.catalogs.edit', [$slug, $record->id]))->assertOk();
            }
        }
    }

    public function test_bulk_imports_categories_from_csv(): void
    {
        $csv = "\xEF\xBB\xBFnombre;color;orden;estado\nSOPAS;#ff0000;7;Activo\n\nJUGOS;;;inactivo\n";

        $this->get(route('admin.catalogs.index', 'categories'))->assertSee('Carga masiva');
        $this->post(route('admin.catalogs.import', 'categories'), ['file' => UploadedFile::fake()->createWithContent('categorias.csv', $csv)])
            ->assertRedirect(route('admin.catalogs.index', 'categories'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('ok', 'Carga masiva completada: 2 registros creados.');

        $sopas = Category::where('group_name', 'SOPAS')->firstOrFail();
        $this->assertSame('#ff0000', $sopas->color);
        $this->assertSame(7, (int) $sopas->order_number);
        $this->assertSame((string) $sopas->id, $sopas->group_code);
        $jugos = Category::where('group_name', 'JUGOS')->firstOrFail();
        $this->assertSame('INACTIVE', $jugos->status);
        $this->assertSame(8, (int) $jugos->order_number);
    }

    public function test_bulk_import_saves_nothing_when_a_row_fails(): void
    {
        $existing = Category::firstOrFail()->group_name;
        $before = Category::count();
        $csv = "nombre,color,orden,estado\nSOPAS,,1,Activo\n,,2,Activo\n{$existing},,,\nPASTAS,,abc,\nSOPAS,,,\n";

        $response = $this->post(route('admin.catalogs.import', 'categories'), ['file' => UploadedFile::fake()->createWithContent('c.csv', $csv)])
            ->assertSessionHasErrors('file');

        $errors = implode("\n", session('errors')->get('file'));
        $this->assertStringContainsString('Fila 3:', $errors);
        $this->assertStringNotContainsString('Fila 4:', $errors); // ya existe: se actualizaría
        $this->assertStringContainsString('Fila 5:', $errors);
        $this->assertStringContainsString('Fila 6:', $errors);
        $this->assertStringNotContainsString('Fila 2:', $errors);
        $this->assertSame($before, Category::count());
    }

    public function test_bulk_imports_categories_from_excel(): void
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([
            ['Nombre', 'Color', 'Orden', 'Estado'],
            ['ENSALADAS', '#00ff00', 9, 'Inactivo'],
            ['CAFÉS', null, null, null],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        (new Xlsx($book))->save($path);

        $this->post(route('admin.catalogs.import', 'categories'), ['file' => new UploadedFile($path, 'categorias.xlsx', null, null, true)])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('ok', 'Carga masiva completada: 2 registros creados.');

        $ensaladas = Category::where('group_name', 'ENSALADAS')->firstOrFail();
        $this->assertSame(9, (int) $ensaladas->order_number);
        $this->assertSame('INACTIVE', $ensaladas->status);
        $cafes = Category::where('group_name', 'CAFÉS')->firstOrFail();
        $this->assertSame(10, (int) $cafes->order_number);
        $this->assertSame('ACTIVE', $cafes->status);
    }

    public function test_the_template_is_an_excel_with_the_import_columns(): void
    {
        $response = $this->get(route('admin.catalogs.import.template', 'categories'))
            ->assertOk()
            ->assertDownload('plantilla-categories.xlsx');

        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $response->streamedContent());
        $sheet = IOFactory::createReader('Xlsx')->load($path)->getSheet(0);

        $this->assertSame(['nombre', 'color', 'orden', 'estado'], $sheet->rangeToArray('A1:D1')[0]);
        $this->assertSame(DataValidation::TYPE_LIST, $sheet->getCell('D2')->getDataValidation()->getType());

        $this->get(route('admin.catalogs.import.template', 'customers'))->assertNotFound();
    }

    public function test_bulk_imports_supplies_from_excel(): void
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([
            ['Nombre', 'Unidad', 'Stock mínimo', 'Costo unitario', 'Estado'],
            ['HARINA', 'KILOGRAMO', 10, 8.5, null],
            ['ACEITE', 'lt', null, null, 'Inactivo'],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        (new Xlsx($book))->save($path);

        $this->get(route('admin.catalogs.index', 'supplies'))->assertSee('Carga masiva');
        $this->post(route('admin.catalogs.import', 'supplies'), ['file' => new UploadedFile($path, 'insumos.xlsx', null, null, true)])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('ok', 'Carga masiva completada: 2 registros creados.');

        $harina = Supply::where('supply_name', 'HARINA')->firstOrFail();
        $this->assertSame('KG', $harina->measure);
        $this->assertEquals(10, $harina->min_stock);
        $this->assertEquals(8.5, $harina->cost_price);
        $this->assertSame('ACTIVE', $harina->status);
        $this->assertSame((string) $harina->id, $harina->supply_code);
        $aceite = Supply::where('supply_name', 'ACEITE')->firstOrFail();
        $this->assertSame('LT', $aceite->measure);
        $this->assertSame('INACTIVE', $aceite->status);
    }

    public function test_supplies_import_rejects_unknown_units_and_repeated_names(): void
    {
        $before = Supply::count();
        $csv = "nombre,unidad,stock_minimo,costo_unitario,estado\nLIMÓN,UND,,,\nPAPA,KILOS,,,\nSAL,,,,\nAJO,GR,-1,,\nlimón,UND,,,\n";

        $this->post(route('admin.catalogs.import', 'supplies'), ['file' => UploadedFile::fake()->createWithContent('i.csv', $csv)])
            ->assertSessionHasErrors('file');

        $errors = implode("\n", session('errors')->get('file'));
        foreach ([3, 4, 5] as $line) {
            $this->assertStringContainsString("Fila {$line}:", $errors);
        }
        $this->assertStringContainsString('Fila 6: «LIMÓN» está repetido en la fila 2.', $errors);
        // El error dice qué unidad vino y cuáles hay registradas
        $this->assertStringContainsString('Fila 3: unidad de medida «KILOS» no existe. Use:', $errors);
        $this->assertStringContainsString('KILOGRAMO (KG)', $errors);
        $this->assertSame($before, Supply::count());

        $this->get(route('admin.catalogs.import.template', 'supplies'))->assertOk()->assertDownload('plantilla-supplies.xlsx');
    }

    public function test_supplies_import_updates_the_existing_ones(): void
    {
        $papa = Supply::create(['supply_name' => 'PAPA', 'measure' => 'KG', 'min_stock' => 3, 'cost_price' => 4, 'status' => 'ACTIVE']);
        $before = Supply::count();
        $csv = "nombre,unidad,stock_minimo,costo_unitario,estado\npapa,GR,500,,\nCAMOTE,KG,1,6,\n";

        $this->post(route('admin.catalogs.import', 'supplies'), ['file' => UploadedFile::fake()->createWithContent('i.csv', $csv)])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('ok', 'Carga masiva completada: 1 insumo creado y 1 insumo actualizado.');

        $this->assertSame($before + 1, Supply::count());
        $papa->refresh();
        $this->assertSame('PAPA', $papa->supply_name); // conserva el nombre registrado
        $this->assertSame('GR', $papa->measure);
        $this->assertEquals(500, $papa->min_stock);
        $this->assertEquals(4, $papa->cost_price); // celda vacía: no cambia
        $this->assertSame('ACTIVE', $papa->status);
    }

    public function test_bulk_imports_tables_per_branch(): void
    {
        $main = Branch::firstOrFail();
        $north = Branch::create(['name' => 'NORTE', 'status' => 'ACTIVE']);
        $existing = DiningTable::create(['table_number' => 'T1', 'branch_id' => $main->id, 'order_number' => 50, 'status' => 'ACTIVE']);
        $deleted = DiningTable::create(['table_number' => 'T9', 'branch_id' => $main->id, 'order_number' => 60, 'status' => 'DELETED']);
        $csv = "mesa,sucursal,orden,estado\nt1,{$main->name},,Inactivo\nT1,norte,,\nT2,NORTE,,\nT9,{$main->name},,\n";

        $this->get(route('admin.catalogs.index', 'dining_tables'))->assertSee('Carga masiva');
        $this->post(route('admin.catalogs.import', 'dining_tables'), ['file' => UploadedFile::fake()->createWithContent('mesas.csv', $csv)])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('ok');

        // La misma mesa en la misma sucursal se actualiza; en otra sucursal es otra mesa
        $existing->refresh();
        $this->assertSame('INACTIVE', $existing->status);
        $this->assertSame(50, (int) $existing->order_number);
        $this->assertSame([1, 2], DiningTable::where('branch_id', $north->id)->orderBy('order_number')->pluck('order_number')->map(fn ($n) => (int) $n)->all());

        // La mesa eliminada no se reactiva: se crea una nueva al final de su sucursal
        $this->assertSame('DELETED', $deleted->fresh()->status);
        $new = DiningTable::where('table_number', 'T9')->where('status', 'ACTIVE')->firstOrFail();
        $this->assertSame(61, (int) $new->order_number);
    }

    public function test_tables_import_rejects_unknown_branches_and_repeated_rows(): void
    {
        $main = Branch::firstOrFail()->name;
        $before = DiningTable::count();
        $csv = "mesa,sucursal,orden,estado\nT1,{$main},,\nT2,NO EXISTE,,\nt1,{$main},,\n";

        $this->post(route('admin.catalogs.import', 'dining_tables'), ['file' => UploadedFile::fake()->createWithContent('m.csv', $csv)])
            ->assertSessionHasErrors('file');

        $errors = implode("\n", session('errors')->get('file'));
        $this->assertStringContainsString('Fila 3: sucursal «NO EXISTE» no existe', $errors);
        $this->assertStringContainsString('Fila 4: «t1 / '.$main.'» está repetido en la fila 2.', $errors);
        $this->assertSame($before, DiningTable::count());
        $this->get(route('admin.catalogs.import.template', 'dining_tables'))->assertOk()->assertDownload('plantilla-dining_tables.xlsx');
    }

    public function test_bulk_import_rejects_missing_columns_and_unreadable_files(): void
    {
        $this->post(route('admin.catalogs.import', 'categories'), ['file' => UploadedFile::fake()->createWithContent('c.csv', "nombre;color\nSOPAS;\n")])
            ->assertSessionHasErrors('file');
        $this->post(route('admin.catalogs.import', 'categories'), ['file' => UploadedFile::fake()->createWithContent('c.xlsx', 'no es un excel')])
            ->assertSessionHasErrors('file');
        $this->post(route('admin.catalogs.import', 'categories'), ['file' => UploadedFile::fake()->createWithContent('c.pdf', 'x')])
            ->assertSessionHasErrors('file');
    }

    public function test_the_order_is_optional(): void
    {
        $last = (int) Category::max('order_number');

        $this->post(route('admin.catalogs.store', 'categories'), ['group_name' => 'SOPAS', 'order_number' => '', 'status' => 'ACTIVE'])
            ->assertSessionHasNoErrors();
        $category = Category::where('group_name', 'SOPAS')->firstOrFail();
        $this->assertSame($last + 1, (int) $category->order_number);

        $this->put(route('admin.catalogs.update', ['categories', $category->id]), ['group_name' => 'SOPAS', 'order_number' => '', 'status' => 'ACTIVE'])
            ->assertSessionHasNoErrors();
        $this->assertSame($last + 1, (int) $category->fresh()->order_number);

        $branch = Branch::firstOrFail();
        $lastTable = (int) DiningTable::where('branch_id', $branch->id)->max('order_number');
        $this->post(route('admin.catalogs.store', 'dining_tables'), ['table_number' => 'T99', 'branch_id' => $branch->id, 'status' => 'ACTIVE'])
            ->assertSessionHasNoErrors();
        $this->assertSame($lastTable + 1, (int) DiningTable::where('table_number', 'T99')->firstOrFail()->order_number);

        $this->post(route('admin.catalogs.store', 'report_groups'), ['group_name' => 'PRESAS'])->assertSessionHasNoErrors();
    }

    public function test_catalog_missing_gives_404(): void
    {
        $this->get('/admin/catalogos/no-existe')->assertNotFound();
    }
}
