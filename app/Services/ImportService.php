<?php

namespace App\Services;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Exception as ReaderException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * Nomenclature import from Excel/CSV (spec §9, criterion 11.2). The first
 * row of the first sheet is the header; every data row is validated on its
 * own: a broken row is collected as an error and does not stop the import
 * and does not create a record.
 */
class ImportService
{
    /** Columns in the file order: name, unit, price (rubles), stock, min stock. */
    protected const COLUMN_NAME = 0;

    protected const COLUMN_UNIT = 1;

    protected const COLUMN_PRICE = 2;

    protected const COLUMN_STOCK_QTY = 3;

    protected const COLUMN_MIN_STOCK_QTY = 4;

    public function __construct(protected MaterialService $materials) {}

    /**
     * @return array{created: int, errors: list<array{row: int, message: string}>}
     */
    public function importMaterials(Tenant $tenant, UploadedFile $file, User $user): array
    {
        $rows = $this->readRows($file);

        $created = 0;
        $errors = [];

        DB::transaction(function () use ($rows, $tenant, $user, &$created, &$errors): void {
            // Skip the header row; the row number is the number in the file, from one.
            foreach (array_slice($rows, 1) as $index => $cells) {
                $row = $index + 2;

                if ($this->isEmptyRow($cells)) {
                    continue;
                }

                $attributes = $this->materialAttributes($cells, $row, $errors);

                if ($attributes === null) {
                    continue;
                }

                $this->materials->create($tenant, $attributes, $user->id);
                $created++;
            }
        });

        return ['created' => $created, 'errors' => $errors];
    }

    /**
     * The cells of the first sheet, rows and columns as numeric lists.
     *
     * @return list<list<string>>
     */
    protected function readRows(UploadedFile $file): array
    {
        try {
            $spreadsheet = IOFactory::load($file->getPathname());
        } catch (ReaderException $e) {
            throw ValidationException::withMessages([
                'file' => __('Не удалось прочитать файл. Поддерживаются XLSX и CSV.'),
            ]);
        }

        try {
            $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);
        } finally {
            $this->disconnect($spreadsheet);
        }

        return $rows;
    }

    protected function disconnect(Spreadsheet $spreadsheet): void
    {
        $spreadsheet->disconnectWorksheets();
    }

    /**
     * A row of only empty cells is not an error, it is skipped.
     *
     * @param  list<string>  $cells
     */
    protected function isEmptyRow(array $cells): bool
    {
        return trim(implode('', $cells)) === '';
    }

    /**
     * The attributes of one material from the cells; a broken cell puts a
     * message into $errors and returns null — no record for this row.
     *
     * @param  list<string>  $cells
     * @param  list<array{row: int, message: string}>  $errors
     * @return array<string, mixed>|null
     */
    protected function materialAttributes(array $cells, int $row, array &$errors): ?array
    {
        $name = $this->cell($cells, self::COLUMN_NAME);

        if ($name === '') {
            $errors[] = ['row' => $row, 'message' => __('Не указано наименование материала.')];

            return null;
        }

        $unit = $this->cell($cells, self::COLUMN_UNIT);

        if ($unit === '') {
            $errors[] = ['row' => $row, 'message' => __('Не указана единица измерения.')];

            return null;
        }

        // The price is required (like on the screen); the quantities default
        // to zero when the cell is empty.
        $price = $this->normalizedCell($cells, self::COLUMN_PRICE);

        if (! $this->isValidNumber($price)) {
            $errors[] = ['row' => $row, 'message' => __('Цена должна быть числом.')];

            return null;
        }

        $stockQty = $this->normalizedCell($cells, self::COLUMN_STOCK_QTY);

        if ($stockQty !== '' && ! $this->isValidNumber($stockQty)) {
            $errors[] = ['row' => $row, 'message' => __('Остаток должен быть числом.')];

            return null;
        }

        $minStockQty = $this->normalizedCell($cells, self::COLUMN_MIN_STOCK_QTY);

        if ($minStockQty !== '' && ! $this->isValidNumber($minStockQty)) {
            $errors[] = ['row' => $row, 'message' => __('Минимальный остаток должен быть числом.')];

            return null;
        }

        return [
            'name' => $name,
            'unit' => $unit,
            'price' => (int) round((float) $price * 100), // rubles to kopecks (spec §4)
            'stock_qty' => $stockQty === '' ? 0.0 : (float) $stockQty,
            'min_stock_qty' => $minStockQty === '' ? 0.0 : (float) $minStockQty,
            'lot_size' => null,
        ];
    }

    /**
     * The cell with the thousand spaces removed and the decimal comma
     * replaced, or an empty string when the cell is empty («not set»).
     *
     * @param  list<string>  $cells
     */
    protected function normalizedCell(array $cells, int $column): string
    {
        return str_replace(["\u{00A0}", ' ', ','], ['', '', '.'], $this->cell($cells, $column));
    }

    protected function isValidNumber(string $value): bool
    {
        return $value !== '' && is_numeric($value);
    }

    /**
     * @param  list<string>  $cells
     */
    protected function cell(array $cells, int $column): string
    {
        return trim((string) ($cells[$column] ?? ''));
    }
}
