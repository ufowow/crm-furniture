<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesWorkspace;
use App\Models\Document;
use App\Models\DocumentTemplate;
use App\Models\Order;
use App\Models\Permission;
use App\Services\DocumentService;
use App\Services\DocumentTemplateService;
use App\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Documents of the workspace (spec §8.5): the list with the order filter, the
 * preview, the PDF and the stub of sending, plus the templates. JSON for the
 * API, HTML for the screens — the list screen is left to the views, the
 * preview is the rendered template body itself.
 */
class DocumentController extends Controller
{
    use ResolvesWorkspace;

    public function __construct(
        protected TenantContext $context,
        protected DocumentService $documents,
        protected DocumentTemplateService $templates,
    ) {}

    /**
     * Documents by the documents.view scope: with the 'own' one — the
     * documents of the user's orders (spec §6.3). The route is not gated by
     * `can:` — the scope filters the list here, users without documents.view
     * are rejected.
     */
    public function index(Request $request): JsonResponse|View
    {
        $this->requireTenant();

        $user = $request->user();
        $scope = $user?->scopeFor('documents.view');

        abort_if($scope === null, 403);

        $documents = Document::query()
            ->with(['order.status', 'order.client', 'template'])
            ->when($scope === Permission::SCOPE_OWN, fn (Builder $query) => $query
                ->whereHas('order', fn (Builder $query) => $query
                    ->where(fn (Builder $query) => $query
                        ->where('assignee_id', $user->id)
                        ->orWhere('created_by', $user->id))))
            ->when($request->filled('order_id'), fn (Builder $query) => $query
                ->where('order_id', (int) $request->input('order_id')))
            ->orderBy('id')
            ->get();

        if (! $request->wantsJson()) {
            return view('documents.index', $this->listView($request, $user, $documents));
        }

        return response()->json([
            'data' => $documents->map(fn (Document $document) => $this->present($document))->all(),
        ]);
    }

    /**
     * Generate a document by a template of the workspace (the block
     * «Документы» of the order card, criterion 11.8).
     */
    public function store(Request $request, Order $order): JsonResponse|RedirectResponse
    {
        $tenant = $this->requireTenant();

        $data = $request->validate([
            'template_id' => ['required', Rule::exists('document_templates', 'id')->where('tenant_id', $tenant->id)],
        ]);

        $template = DocumentTemplate::query()->findOrFail((int) $data['template_id']);

        $document = $this->documents->generate($order, $template, $request->user());

        if ($request->wantsJson()) {
            return response()->json(['data' => $this->present($document)], 201);
        }

        return redirect()->route('orders.show', $order)
            ->with('success', __('Документ :number создан.', ['number' => $document->number]));
    }

    /**
     * JSON card of the document; the HTML branch is the preview: the rendered
     * template body without any layout of the screens (spec §8.5).
     */
    public function show(Request $request, Document $document): JsonResponse|Response
    {
        $this->requireTenant();

        if (! $request->wantsJson()) {
            $template = $document->template;

            abort_if($template === null, 404);

            return response($this->documents->renderTemplate($template, $document->order))
                ->header('Content-Type', 'text/html; charset=UTF-8');
        }

        return response()->json(['data' => $this->present($document)]);
    }

    /**
     * Download of the PDF from the local disk (spec §8.5, criterion 11.8).
     */
    public function pdf(Request $request, Document $document): StreamedResponse
    {
        $this->requireTenant();

        abort_if($document->file_path === null, 404);

        return Storage::disk('local')->download($document->file_path, $document->number.'.pdf');
    }

    /**
     * Stub of the delivery to the client (spec §5 rule 5): only the `sent_at`
     * mark for now.
     */
    public function send(Request $request, Document $document): JsonResponse|RedirectResponse
    {
        $this->requireTenant();

        $document = $this->documents->markSent($document, $request->user());

        if ($request->wantsJson()) {
            return response()->json(['data' => $this->present($document)]);
        }

        return redirect()->route('documents.index')
            ->with('success', __('Документ :number отправлен клиенту.', ['number' => $document->number]));
    }

    /**
     * Deletion of the document, logged (spec §5 rule 7).
     */
    public function destroy(Request $request, Document $document): JsonResponse|RedirectResponse
    {
        $this->requireTenant();

        $number = $document->number;

        $this->documents->delete($document, $request->user());

        if ($request->wantsJson()) {
            return response()->json(['data' => ['id' => $document->id, 'deleted' => true]]);
        }

        return redirect()->route('documents.index')
            ->with('success', __('Документ :number удалён.', ['number' => $number]));
    }

    /**
     * Templates of the workspace (spec §4.3). Reading follows documents.view,
     * editing — documents.generate: who generates documents, edits their
     * forms (the catalog of §6.3 has no documents.manage — see DECISIONS).
     */
    public function templates(Request $request): JsonResponse|View
    {
        $this->requireTenant();

        $templates = DocumentTemplate::query()->orderBy('type')->orderBy('name')->get();

        if (! $request->wantsJson()) {
            // The template opened through ?edit=ID is edited on the same screen
            // (the pattern of the stock screen).
            $editId = $request->integer('edit');

            return view('documents.templates', [
                'templates' => $templates,
                'types' => $this->types(),
                'editing' => $editId > 0 ? $templates->firstWhere('id', $editId) : null,
                'canEdit' => (bool) $request->user()?->can('documents.generate'),
            ]);
        }

        return response()->json([
            'data' => $templates->map(fn (DocumentTemplate $template) => $this->presentTemplate($template))->all(),
        ]);
    }

    public function storeTemplate(Request $request): JsonResponse|RedirectResponse
    {
        $tenant = $this->requireTenant();

        $template = $this->templates->create($tenant, $this->validateTemplate($request));

        if ($request->wantsJson()) {
            return response()->json(['data' => $this->presentTemplate($template)], 201);
        }

        return redirect()->route('documents.templates.index')
            ->with('success', __('Шаблон «:name» создан.', ['name' => $template->name]));
    }

    public function updateTemplate(Request $request, DocumentTemplate $template): JsonResponse|RedirectResponse
    {
        $this->requireTenant();

        $template = $this->templates->update($template, $this->validateTemplate($request));

        if ($request->wantsJson()) {
            return response()->json(['data' => $this->presentTemplate($template)]);
        }

        return redirect()->route('documents.templates.index')
            ->with('success', __('Шаблон «:name» сохранён.', ['name' => $template->name]));
    }

    /**
     * Deleting is allowed even with documents referring to the template (spec
     * §4.3: nullOnDelete — see DECISIONS), the generated documents keep their
     * numbers and files.
     */
    public function destroyTemplate(Request $request, DocumentTemplate $template): JsonResponse|RedirectResponse
    {
        $this->requireTenant();

        $name = $template->name;

        $this->templates->delete($template);

        if ($request->wantsJson()) {
            return response()->json(['data' => ['id' => $template->id, 'deleted' => true]]);
        }

        return redirect()->route('documents.templates.index')
            ->with('success', __('Шаблон «:name» удалён.', ['name' => $name]));
    }

    /**
     * @return array<string, mixed>
     */
    protected function present(Document $document): array
    {
        return [
            'id' => $document->id,
            'order_id' => $document->order_id,
            'order_number' => $document->order->number,
            // The name of the client is not a financial field (spec §6.3): it
            // goes to the list screen and to the API as the rest of the card.
            'client_name' => $document->order?->client?->name,
            'template_id' => $document->template_id,
            'template_name' => $document->template?->name,
            'type' => $document->type,
            'number' => $document->number,
            'generated_at' => $document->generated_at?->toISOString(),
            'sent_at' => $document->sent_at?->toISOString(),
            'file_path' => $document->file_path,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function presentTemplate(DocumentTemplate $template): array
    {
        return [
            'id' => $template->id,
            'type' => $template->type,
            'name' => $template->name,
            'body' => $template->body,
            'is_default' => $template->is_default,
        ];
    }

    /**
     * Data of the documents screen (the views are a separate part of the
     * stage): the documents, the order of the filter and the rights of the
     * blocks.
     *
     * @param  Collection<int, Document>  $documents
     * @return array<string, mixed>
     */
    protected function listView(Request $request, ?Authenticatable $user, Collection $documents): array
    {
        $orderId = (int) $request->input('order_id');

        return [
            'documents' => $documents->map(fn (Document $document) => $this->present($document))->all(),
            'order' => $orderId > 0 ? Order::query()->find($orderId) : null,
            'types' => $this->types(),
            'canGenerate' => (bool) $user?->can('documents.generate'),
            'canSend' => (bool) $user?->can('documents.send'),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function types(): array
    {
        return DocumentTemplate::TYPE_LABELS;
    }

    /**
     * @return array{type: string, name: string, body: string, is_default: bool}
     */
    protected function validateTemplate(Request $request): array
    {
        $data = $request->validate([
            'type' => ['required', Rule::in([DocumentTemplate::TYPE_INVOICE, DocumentTemplate::TYPE_ACT])],
            'name' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:50000'],
        ]);

        $data['is_default'] = $request->boolean('is_default');

        return $data;
    }
}
