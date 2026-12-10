<?php

namespace App\Services;

use App\Models\Operation;
use App\Models\ProductLine;
use App\Models\Tenant;
use App\Support\IndustryPresets;
use Illuminate\Support\Facades\DB;

/**
 * Industry presets (spec §7): the workspace is configured by data, not by
 * code — the terminology, the statuses, the custom fields, the document
 * templates, the calculation settings and the sample nomenclature. A second
 * industry connects without code changes (plan, stage 7); everything created
 * here stays editable by the user afterwards.
 */
class IndustryPresetService
{
    public function __construct(
        protected RoleService $roles,
        protected OrderStatusService $orderStatuses,
        protected DocumentTemplateService $documentTemplates,
        protected OperationService $operations,
        protected MaterialService $materials,
    ) {}

    /**
     * Apply the preset of the chosen industry, or the legacy defaults of a
     * workspace created without a preset (the same statuses and templates the
     * workspaces got before the presets, without terminology and samples).
     */
    public function apply(Tenant $tenant, ?string $preset): void
    {
        $data = IndustryPresets::find($preset) ?? IndustryPresets::base();

        DB::transaction(function () use ($tenant, $data): void {
            // The settings go first: the price of the «Работа» operation is
            // the hourly rate of the workspace at the moment of creation.
            $this->applySettings($tenant, $data);
            $this->roles->createPresets($tenant);
            $this->orderStatuses->createDefaults($tenant, $data['order_statuses']);
            $this->documentTemplates->createDefaults($tenant, $data['document_templates']);
            $this->operations->ensureWorkOperation($tenant);
            $this->createCustomFieldDefs($tenant, $data['custom_field_defs']);
            $this->createSamples($tenant, $data);
        });
    }

    /**
     * The calculation settings and the terminology go into tenants.settings
     * (spec §4.1, §4.4). An empty preset writes nothing: the workspace
     * without a preset keeps the null settings it always had.
     *
     * @param  array<string, mixed>  $data
     */
    protected function applySettings(Tenant $tenant, array $data): void
    {
        $settings = $data['settings'];

        if ($data['terminology'] !== []) {
            $settings['terminology'] = array_merge(
                $tenant->settings['terminology'] ?? [],
                $data['terminology'],
            );
        }

        if ($settings === []) {
            return;
        }

        $tenant->update(['settings' => array_merge($tenant->settings ?? [], $settings)]);
    }

    /**
     * The custom fields of the entities (spec §4.4).
     *
     * @param  list<array{entity: string, key: string, label: string, type: string, options: mixed, required: bool, position: int}>  $defs
     */
    protected function createCustomFieldDefs(Tenant $tenant, array $defs): void
    {
        foreach ($defs as $def) {
            $tenant->customFieldDefs()->create($def + ['is_active' => true]);
        }
    }

    /**
     * The samples are real records (criterion 11.1): the materials with a
     * purchase movement, the operations, the products with the composition
     * lines, the asset. The lines refer to the samples by name; the keyword
     * `work` stands for the system operation «Работа».
     *
     * @param  array<string, mixed>  $data
     */
    protected function createSamples(Tenant $tenant, array $data): void
    {
        if ($data['sample_materials'] === [] && $data['sample_products'] === [] && $data['sample_assets'] === []) {
            return;
        }

        $materials = [];

        foreach ($data['sample_materials'] as $row) {
            $materials[$row['name']] = $this->materials->create($tenant, $row);
        }

        $operations = [];

        foreach ($data['sample_operations'] as $row) {
            $operations[$row['name']] = $tenant->operations()->create(
                ['kind' => Operation::KIND_INTERNAL, 'is_active' => true] + $row,
            );
        }

        foreach ($data['sample_products'] as $row) {
            $product = $tenant->products()->create([
                'name' => $row['name'],
                'description' => $row['description'] ?? null,
            ]);

            $position = 0;

            foreach ($row['lines'] as $line) {
                $product->lines()->create(
                    ['position' => $position++] + (
                        $line['line_type'] === ProductLine::TYPE_MATERIAL
                            ? ['line_type' => $line['line_type'], 'material_id' => $materials[$line['name']]->id, 'qty' => $line['qty']]
                            : ['line_type' => $line['line_type'], 'operation_id' => $this->operationId($line['name'], $operations, $tenant), 'qty' => $line['qty']]
                    ),
                );
            }
        }

        foreach ($data['sample_assets'] as $row) {
            $tenant->assets()->create($row);
        }
    }

    /**
     * Id of the operation of a sample line: the keyword `work` resolves to
     * the system operation «Работа», otherwise to a sample operation.
     *
     * @param  array<string, Operation>  $operations
     */
    protected function operationId(string $name, array $operations, Tenant $tenant): int
    {
        if ($name === Operation::SYSTEM_LINE) {
            return $this->operations->ensureWorkOperation($tenant)->id;
        }

        return $operations[$name]->id;
    }
}
