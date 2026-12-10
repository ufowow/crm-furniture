<?php

namespace Tests\Feature\Industry;

use App\Models\Material;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * The screen of the nomenclature import (spec §9, criterion 11.2): the form
 * is visible to the editors of materials who see the purchase prices, the
 * result of the upload shows the created count and the list of the row
 * errors on the screen.
 */
class ImportScreensTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    protected const HEADER = "Наименование,Ед.,Цена,Остаток,Мин. остаток\n";

    public function test_import_form_is_visible_to_material_editors_who_see_prices(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->get('/stock')
            ->assertOk()
            ->assertSee('Импорт номенклатуры')
            ->assertSee('первая строка — заголовок')
            ->assertSee('enctype="multipart/form-data"', false)
            ->assertSee('name="file"', false);

        // The keeper edits the stock, but the purchase prices are hidden from
        // him (spec §6.3) — the import of materials with prices is hidden too.
        $keeper = $this->addMember($tenant, $this->roleByName($tenant, 'Кладовщик'));
        $this->actAsMember($keeper, $tenant)
            ->get('/stock')
            ->assertOk()
            ->assertDontSee('Импорт номенклатуры');

        // The editor of materials with the right to see the prices — the form is there.
        $editor = $this->memberWithRole($tenant, [
            'stock.view' => 'all',
            'stock.edit' => 'all',
            'finance.view_cost' => 'all',
        ]);
        $this->actAsMember($editor, $tenant)->get('/stock')->assertOk()->assertSee('Импорт номенклатуры');
    }

    public function test_csv_upload_shows_the_created_count_and_the_row_errors(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $csv = self::HEADER
            ."Труба 20×20,м,150,5,1\n"   // ok, row 2
            .",м,150,5,1\n"              // no name, row 3
            ."Краска,кг,много,5,1\n";    // price is not a number, row 4

        $this->actAsMember($owner, $tenant)
            ->followingRedirects()
            ->post('/materials/import', ['file' => UploadedFile::fake()->createWithContent('materials.csv', $csv)])
            ->assertOk()
            ->assertSee('Создано материалов: 1')
            ->assertSee('Строки с ошибками не записаны')
            ->assertSee('строка 3')
            ->assertSee('Не указано наименование материала.')
            ->assertSee('строка 4')
            ->assertSee('Цена должна быть числом.');

        // The broken rows created no records.
        $this->assertSame(
            ['Труба 20×20'],
            Material::query()->where('tenant_id', $tenant->id)->pluck('name')->all(),
        );
    }

    public function test_clean_import_shows_the_created_count_without_the_error_block(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->followingRedirects()
            ->post('/materials/import', [
                'file' => UploadedFile::fake()->createWithContent('materials.csv', self::HEADER."Лист 3 мм,м²,350,,\n"),
            ])
            ->assertOk()
            ->assertSee('Создано материалов: 1')
            ->assertDontSee('Строки с ошибками не записаны');
    }
}
