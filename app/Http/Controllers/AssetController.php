<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesWorkspace;
use App\Models\Asset;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Assets of service (spec §4.2): the cars of an auto repair shop. The rights
 * of the client area (DECISIONS): assets are a part of the client record,
 * `clients.view` reads them, `clients.edit` changes them.
 */
class AssetController extends Controller
{
    use ResolvesWorkspace;

    public function __construct(protected TenantContext $context) {}

    public function index(Request $request): JsonResponse
    {
        $this->requireTenant();

        $assets = Asset::query()->with('client')->orderBy('title')->get();

        return response()->json([
            'data' => $assets->map(fn (Asset $asset) => $this->present($asset))->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenant = $this->requireTenant();

        $asset = $tenant->assets()->create($this->validateAsset($tenant, $request));

        return response()->json(['data' => $this->present($asset->load('client'))], 201);
    }

    public function update(Request $request, Asset $asset): JsonResponse
    {
        $this->requireTenant();

        $asset->update($this->validateAsset($asset->tenant, $request));

        return response()->json(['data' => $this->present($asset->load('client'))]);
    }

    public function destroy(Asset $asset): JsonResponse
    {
        $this->requireTenant();

        $asset->delete();

        return response()->json(['data' => ['id' => $asset->id, 'deleted' => true]]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function validateAsset(Tenant $tenant, Request $request): array
    {
        return $request->validate([
            // The client of another workspace does not exist for this one (see StockController).
            'client_id' => ['nullable', 'integer', Rule::exists('clients', 'id')->where('tenant_id', $tenant->id)],
            'type' => ['nullable', 'string', 'max:255'],
            'title' => ['required', 'string', 'max:255'],
            'custom_fields' => ['nullable', 'array'],
        ]) + ['type' => $request->input('type', Asset::TYPE_VEHICLE)];
    }

    /**
     * @return array<string, mixed>
     */
    protected function present(Asset $asset): array
    {
        return [
            'id' => $asset->id,
            'client_id' => $asset->client_id,
            'client_name' => $asset->client?->name,
            'type' => $asset->type,
            'title' => $asset->title,
            'custom_fields' => $asset->custom_fields,
        ];
    }
}
