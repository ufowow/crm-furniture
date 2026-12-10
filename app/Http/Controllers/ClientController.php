<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesWorkspace;
use App\Models\Client;
use App\Models\CustomFieldDef;
use App\Models\Tenant;
use App\Support\CustomFields;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Clients of the workspace (spec §4.2). JSON for the API, HTML for the screen
 * (?edit=ID opens the editor).
 */
class ClientController extends Controller
{
    use ResolvesWorkspace;

    public function __construct(protected TenantContext $context) {}

    public function index(Request $request): JsonResponse|View
    {
        $this->requireTenant();

        $clients = Client::query()->orderBy('name')->get();

        if ($request->wantsJson()) {
            return response()->json([
                'data' => $clients->map(fn (Client $client) => $this->present($client))->all(),
            ]);
        }

        $editId = $request->integer('edit');

        return view('clients.index', [
            'clients' => $clients,
            'editing' => $editId > 0 ? $clients->firstWhere('id', $editId) : null,
            // The custom fields of the client (spec §4.4).
            'fieldDefs' => CustomFields::defs($this->requireTenant(), CustomFieldDef::ENTITY_CLIENT),
            'canEdit' => (bool) $request->user()?->can('clients.edit'),
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $tenant = $this->requireTenant();

        $client = Client::create(
            $this->validateClient($request, $tenant)
            + ['custom_fields' => CustomFields::values($tenant, CustomFieldDef::ENTITY_CLIENT, $request)],
        );

        return $this->saved($request, $client, 'Клиент «:name» создан.', 201);
    }

    public function update(Request $request, Client $client): JsonResponse|RedirectResponse
    {
        $tenant = $this->requireTenant();

        // The new values on top of the stored ones (spec §4.4).
        $client->update(
            $this->validateClient($request, $tenant)
            + ['custom_fields' => CustomFields::merge($client, CustomFields::values($tenant, CustomFieldDef::ENTITY_CLIENT, $request))],
        );

        return $this->saved($request, $client, 'Клиент «:name» сохранён.');
    }

    public function destroy(Request $request, Client $client): JsonResponse|RedirectResponse
    {
        $this->requireTenant();

        $client->delete();

        if ($request->wantsJson()) {
            return response()->json(['data' => ['id' => $client->id, 'deleted' => true]]);
        }

        return redirect()->route('clients.index')->with('success', __('Клиент «:name» удалён.', ['name' => $client->name]));
    }

    /**
     * The values of the custom fields are validated by their definitions
     * (spec §4.4): a required definition makes the field mandatory.
     *
     * @return array<string, string|null>
     */
    protected function validateClient(Request $request, ?Tenant $tenant = null): array
    {
        $tenant ??= $this->requireTenant();

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'note' => ['nullable', 'string'],
        ] + CustomFields::rules($tenant, CustomFieldDef::ENTITY_CLIENT));
    }

    /**
     * JSON payload after a mutation, or back to the screen with a flash message.
     */
    protected function saved(Request $request, Client $client, string $message, int $status = 200): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return response()->json(['data' => $this->present($client)], $status);
        }

        return redirect()->route('clients.index')->with('success', __($message, ['name' => $client->name]));
    }

    /**
     * @return array<string, mixed>
     */
    protected function present(Client $client): array
    {
        return [
            'id' => $client->id,
            'name' => $client->name,
            'phone' => $client->phone,
            'email' => $client->email,
            'note' => $client->note,
            'custom_fields' => $client->custom_fields,
        ];
    }
}
