<?php

namespace Tests\Feature\Industry;

use App\Models\Material;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * Nomenclature import from Excel/CSV (spec §9, criterion 11.2): valid rows
 * become materials with prices (rubles to kopecks) and a purchase movement,
 * broken rows are collected as errors row by row and create no records.
 */
class ImportTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    protected const HEADER = "Наименование,Ед.,Цена,Остаток,Мин. остаток\n";

    public function test_csv_import_creates_materials_with_prices_and_stock(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $csv = self::HEADER
            ."Труба 20×20,м,150.50,12.5,5\n"
            ."Лист 3 мм,м²,350,,\n";

        $response = $this->actAsMember($owner, $tenant)
            ->postJson('/materials/import', ['file' => UploadedFile::fake()->createWithContent('materials.csv', $csv)])
            ->assertOk()
            ->assertJsonPath('data.created', 2)
            ->assertJsonPath('data.errors', []);

        $material = Material::query()->where('tenant_id', $tenant->id)->where('name', 'Труба 20×20')->sole();

        // The price comes in rubles and is stored in kopecks (spec §4).
        $this->assertSame(15050, $material->price);
        $this->assertSame(12.5, (float) $material->stock_qty);
        $this->assertSame(5.0, (float) $material->min_stock_qty);

        // The initial balance is a purchase movement like on the screen.
        $movement = $material->movements()->sole();
        $this->assertSame(StockMovement::REASON_PURCHASE, $movement->reason);
        $this->assertSame($owner->id, $movement->created_by);

        // The row without a quantity creates a material with zero stock.
        $empty = Material::query()->where('tenant_id', $tenant->id)->where('name', 'Лист 3 мм')->sole();
        $this->assertSame(35000, $empty->price);
        $this->assertSame(0, $empty->movements()->count());
    }

    public function test_import_collects_row_errors_and_creates_no_records_for_them(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $csv = self::HEADER
            ."Труба 20×20,м,150,5,1\n"      // ok, row 2
            .",м,150,5,1\n"                  // no name, row 3
            ."Краска,кг,много,5,1\n"         // price is not a number, row 4
            ."Фильтр,шт,600,abcd,2\n"        // stock is not a number, row 5
            ."Лист 3 мм,м²,350,,\n";         // ok, row 6

        $response = $this->actAsMember($owner, $tenant)
            ->postJson('/materials/import', ['file' => UploadedFile::fake()->createWithContent('materials.csv', $csv)])
            ->assertOk();

        $this->assertSame(2, $response->json('data.created'));

        // The errors are listed with the row number in the file (from one).
        $this->assertSame(
            [
                ['row' => 3, 'message' => 'Не указано наименование материала.'],
                ['row' => 4, 'message' => 'Цена должна быть числом.'],
                ['row' => 5, 'message' => 'Остаток должен быть числом.'],
            ],
            $response->json('data.errors'),
        );

        // The broken rows create no records.
        $this->assertSame(
            ['Лист 3 мм', 'Труба 20×20'],
            Material::query()->where('tenant_id', $tenant->id)->orderBy('name')->pluck('name')->all(),
        );
    }

    public function test_xlsx_import_reads_the_first_sheet(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $path = $this->makeXlsx([
            ['Наименование', 'Ед.', 'Цена', 'Остаток', 'Мин. остаток', 'Комментарий'],
            ['Масло моторное 5W-40', 'л', 550, 20, 10, 'лишняя колонка игнорируется'],
            ['Масляный фильтр', 'шт', 600.5, 10, 4],
            ['', '', '', '', ''],
        ]);

        $this->actAsMember($owner, $tenant)
            ->postJson('/materials/import', ['file' => new UploadedFile($path, 'materials.xlsx', null, null, true)])
            ->assertOk()
            ->assertJsonPath('data.created', 2)
            ->assertJsonPath('data.errors', []);

        $material = Material::query()->where('tenant_id', $tenant->id)->where('name', 'Масляный фильтр')->sole();
        $this->assertSame(60050, $material->price);
        $this->assertSame(10.0, (float) $material->stock_qty);
    }

    public function test_import_requires_a_file(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->postJson('/materials/import', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');
    }

    public function test_import_requires_the_material_editor_right(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        // The manager keeps the clients but has no stock.edit (spec §6.4).
        $manager = $this->addMember($tenant, $this->roleByName($tenant, 'Менеджер'));

        $this->actAsMember($manager, $tenant)
            ->post('/materials/import', ['file' => UploadedFile::fake()->createWithContent('materials.csv', self::HEADER)])
            ->assertForbidden();

        $this->assertSame(0, Material::query()->where('tenant_id', $tenant->id)->count());
    }

    /**
     * A real XLSX file built by PhpSpreadsheet.
     *
     * @param  list<list<mixed>>  $rows
     */
    protected function makeXlsx(array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray($rows, null, 'A1');
        $path = tempnam(sys_get_temp_dir(), 'import').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }
}
