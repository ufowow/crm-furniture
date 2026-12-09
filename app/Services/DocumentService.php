<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentTemplate;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Tenant;
use App\Models\User;
use App\Support\AuditLogger;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Documents of the workspace (spec §4.3, §8.5): the template body is HTML with
 * {{...}} placeholders rendered by `strtr` (see DECISIONS — no Blade), the PDF
 * is built by dompdf and stored on the local disk. «Отправка клиенту» is a
 * stub: only the `sent_at` mark (see DECISIONS).
 */
class DocumentService
{
    public function __construct(
        protected OrderService $orders,
        protected AuditLogger $audit,
    ) {}

    /**
     * Substitute the placeholders into the template body. The sums of the
     * order are always rendered (spec §6.3: document rights are separate —
     * those who generate documents see the prices, criterion 11.8).
     */
    public function renderTemplate(DocumentTemplate $template, Order $order): string
    {
        return strtr($template->body, $this->placeholders($order));
    }

    /**
     * Generate a document: render the template, build the PDF, store it and
     * write it down with a sequential number of the workspace (spec §8.5).
     */
    public function generate(Order $order, DocumentTemplate $template, User $user): Document
    {
        return DB::transaction(function () use ($order, $template): Document {
            $document = $order->documents()->create([
                'template_id' => $template->id,
                'type' => $template->type,
                'number' => $this->nextNumber($order->tenant, $template->type),
                'generated_at' => now(),
            ]);

            $path = sprintf('documents/%d/%s.pdf', $order->tenant_id, $document->number);

            Storage::disk('local')->put($path, $this->renderPdf($this->renderTemplate($template, $order)));

            $document->update(['file_path' => $path]);

            $this->audit->log('document.generated', 'document', $document->id, [
                'number' => $document->number,
                'type' => $document->type,
                'order' => $order->number,
                'template' => $template->name,
            ]);

            return $document;
        });
    }

    /**
     * Stub of the delivery to the client (spec §5 rule 5, see DECISIONS):
     * the mark of sending is enough for the MVP.
     */
    public function markSent(Document $document, User $user): Document
    {
        $document->update(['sent_at' => now()]);

        $this->audit->log('document.sent', 'document', $document->id, [
            'number' => $document->number,
            'order' => $document->order->number,
        ]);

        return $document;
    }

    /**
     * Deletion of the document is logged (spec §5 rule 7), the PDF file goes
     * with it.
     */
    public function delete(Document $document, User $user): void
    {
        $number = $document->number;

        if ($document->file_path !== null) {
            Storage::disk('local')->delete($document->file_path);
        }

        $document->delete();

        $this->audit->log('document.deleted', 'document', $document->id, ['number' => $number]);
    }

    /**
     * Number of the tenant per type: СЧ-000001, АКТ-000001… A simple
     * max(number) + 1 counter, the same scheme as the numbers of orders.
     */
    protected function nextNumber(Tenant $tenant, string $type): string
    {
        $prefix = Document::numberPrefix($type);

        $max = Document::query()
            ->where('tenant_id', $tenant->id)
            ->where('type', $type)
            ->max('number');

        $sequence = is_string($max) ? (int) mb_substr($max, mb_strlen($prefix) + 1) : 0;

        return $prefix.'-'.str_pad((string) ($sequence + 1), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Placeholders available to templates (spec §8.5). Missing values come
     * out as empty strings, not as «{{client.phone}}» leftovers.
     *
     * @return array<string, string>
     */
    protected function placeholders(Order $order): array
    {
        $client = $order->client;

        return [
            '{{tenant.name}}' => (string) $order->tenant->name,
            '{{date}}' => now()->format('d.m.Y'),
            '{{order.number}}' => $order->number,
            '{{order.due_date}}' => $order->due_date?->format('d.m.Y') ?? '',
            '{{order.note}}' => (string) $order->note,
            '{{client.name}}' => (string) $client?->name,
            '{{client.phone}}' => (string) $client?->phone,
            '{{client.email}}' => (string) $client?->email,
            // The client has no address in the MVP (spec §4.2) — empty until it appears.
            '{{client.address}}' => (string) ($client?->getAttribute('address') ?? ''),
            '{{items.rows}}' => $this->itemRows($order),
            '{{order.total}}' => $this->formatMoney($this->orders->total($order)),
            '{{order.prepayment}}' => $this->formatMoney($order->prepayment),
            '{{order.balance_due}}' => $this->formatMoney($this->orders->balanceDue($order)),
        ];
    }

    /**
     * Rows of the items table put instead of {{items.rows}}: the placeholder
     * sits inside `<tbody>…</tbody>` of the default templates, so the whole
     * `<tr>` markup of the rows belongs to the service.
     */
    protected function itemRows(Order $order): string
    {
        return $order->items->map(fn (OrderItem $item): string => '<tr>'
            .'<td>'.e($item->product?->name).'</td>'
            .'<td>'.$this->formatQty((float) $item->qty).'</td>'
            .'<td class="amount">'.$this->formatMoney($item->unit_price).'</td>'
            .'<td class="amount">'.$this->formatMoney($this->lineAmount($item)).'</td>'
            .'</tr>')->implode('');
    }

    /**
     * Kopecks → «5 750,00 ₽»: the single money format of the screens
     * (resources/views/orders/show.blade.php and others).
     */
    public function formatMoney(int $kopecks): string
    {
        return number_format($kopecks / 100, 2, ',', ' ').' ₽';
    }

    /**
     * 2.500 → «2,5», 4.000 → «4» — the format of the quantities of the screens.
     */
    protected function formatQty(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 3, ',', ' '), '0'), ',');
    }

    protected function lineAmount(OrderItem $item): int
    {
        return (int) round((float) $item->qty * $item->unit_price);
    }

    /**
     * dompdf is the approved PDF builder (see DECISIONS): pure PHP, a4, no
     * remote resources. «DejaVu Sans» is the default font of the templates —
     * the only bundled one with Cyrillic glyphs.
     */
    protected function renderPdf(string $html): string
    {
        $dompdf = new Dompdf(new Options([
            'defaultFont' => 'DejaVu Sans',
            'isRemoteEnabled' => false,
        ]));

        $dompdf->loadHtml($html);
        $dompdf->setPaper('a4');
        $dompdf->render();

        return (string) $dompdf->output();
    }
}
