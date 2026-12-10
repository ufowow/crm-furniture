<?php

namespace App\Services;

use App\Models\DocumentTemplate;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

class DocumentTemplateService
{
    /**
     * Default templates created with every new workspace (DECISIONS: the
     * simplified forms of stage 5 — an invoice and an act). The body is plain
     * HTML with {{...}} placeholders; the rows of the items table are put
     * instead of {{items.rows}}. «DejaVu Sans» is the dompdf font that
     * contains Cyrillic glyphs.
     *
     * @return array<int, array{type: string, name: string, body: string}>
     */
    public static function defaults(): array
    {
        return [
            [
                'type' => DocumentTemplate::TYPE_INVOICE,
                'name' => 'Счёт на оплату',
                'body' => <<<'HTML'
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<title>Счёт {{order.number}}</title>
<style>
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 12pt; color: #1f2937; }
  h1 { font-size: 16pt; margin: 0 0 4pt; }
  table { width: 100%; border-collapse: collapse; margin-top: 16pt; }
  th, td { border: 1px solid #9ca3af; padding: 6pt 8pt; text-align: left; }
  th { background: #f3f4f6; }
  td.amount, th.amount { text-align: right; }
  .totals { margin-top: 14pt; }
  .totals div { margin: 2pt 0; }
  .totals strong { display: inline-block; width: 200pt; }
</style>
</head>
<body>
<h1>Счёт на оплату № {{order.number}}</h1>
<p>Дата: {{date}}</p>
<p><strong>Исполнитель:</strong> {{tenant.name}}</p>
<p><strong>Заказчик:</strong> {{client.name}}, тел. {{client.phone}}, {{client.email}}, {{client.address}}</p>
<p><strong>Срок исполнения:</strong> {{order.due_date}}</p>
<table>
<thead><tr><th>Наименование</th><th>Кол-во</th><th class="amount">Цена</th><th class="amount">Сумма</th></tr></thead>
<tbody>{{items.rows}}</tbody>
</table>
<div class="totals">
  <div><strong>Итого:</strong> {{order.total}}</div>
  <div><strong>Внесена предоплата:</strong> {{order.prepayment}}</div>
  <div><strong>К оплате:</strong> {{order.balance_due}}</div>
</div>
<p>{{order.note}}</p>
</body>
</html>
HTML,
            ],
            [
                'type' => DocumentTemplate::TYPE_ACT,
                'name' => 'Акт выполненных работ',
                'body' => <<<'HTML'
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<title>Акт {{order.number}}</title>
<style>
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 12pt; color: #1f2937; }
  h1 { font-size: 16pt; margin: 0 0 4pt; }
  table { width: 100%; border-collapse: collapse; margin-top: 16pt; }
  th, td { border: 1px solid #9ca3af; padding: 6pt 8pt; text-align: left; }
  th { background: #f3f4f6; }
  td.amount, th.amount { text-align: right; }
  .totals { margin-top: 14pt; }
  .totals div { margin: 2pt 0; }
  .totals strong { display: inline-block; width: 200pt; }
  .signature { margin-top: 40pt; }
  .signature span { display: inline-block; width: 45%; border-bottom: 1px solid #1f2937; }
</style>
</head>
<body>
<h1>Акт выполненных работ № {{order.number}}</h1>
<p>Дата: {{date}}</p>
<p><strong>Исполнитель:</strong> {{tenant.name}}</p>
<p><strong>Заказчик:</strong> {{client.name}}, тел. {{client.phone}}, {{client.email}}, {{client.address}}</p>
<table>
<thead><tr><th>Наименование</th><th>Кол-во</th><th class="amount">Цена</th><th class="amount">Сумма</th></tr></thead>
<tbody>{{items.rows}}</tbody>
</table>
<div class="totals">
  <div><strong>Итого:</strong> {{order.total}}</div>
  <div><strong>Внесена предоплата:</strong> {{order.prepayment}}</div>
  <div><strong>К оплате:</strong> {{order.balance_due}}</div>
</div>
<p>Работы выполнены в полном объёме, заказчик претензий не имеет.</p>
<p>{{order.note}}</p>
<div class="signature"><span>Исполнитель</span> <span>Заказчик</span></div>
</body>
</html>
HTML,
            ],
        ];
    }

    /**
     * Create the default templates for a new workspace (spec §11.1). Without
     * an argument — the two metalworking templates; an industry preset passes
     * its own `[type, name]` rows, the body of a known type is taken from the
     * defaults (the layout is the same for all industries).
     *
     * @param  list<array{type: string, name: string, body?: string}>|null  $templates
     * @return list<DocumentTemplate>
     */
    public function createDefaults(Tenant $tenant, ?array $templates = null): array
    {
        return DB::transaction(function () use ($tenant, $templates): array {
            return array_map(
                fn (array $template) => $tenant->documentTemplates()->create(
                    $this->fillBody($template) + ['is_default' => true]
                ),
                $templates ?? self::defaults(),
            );
        });
    }

    /**
     * The HTML body comes from the defaults unless the preset brought its own.
     *
     * @param  array{type: string, name: string, body?: string}  $template
     * @return array{type: string, name: string, body: string}
     */
    protected function fillBody(array $template): array
    {
        if (isset($template['body'])) {
            return $template;
        }

        foreach (self::defaults() as $default) {
            if ($default['type'] === $template['type']) {
                return ['type' => $template['type'], 'name' => $template['name'], 'body' => $default['body']];
            }
        }

        return $template + ['body' => ''];
    }

    /**
     * Default template of a type (the `issue_receipt` trigger generates the act
     * by it), null when the workspace has none.
     */
    public function defaultFor(Tenant $tenant, string $type): ?DocumentTemplate
    {
        return $tenant->documentTemplates()
            ->where('type', $type)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();
    }

    /**
     * @param  array{type?: string, name?: string, body?: string, is_default?: bool}  $attributes
     */
    public function create(Tenant $tenant, array $attributes): DocumentTemplate
    {
        return DB::transaction(function () use ($tenant, $attributes): DocumentTemplate {
            $template = $tenant->documentTemplates()->create($attributes);

            if ($template->is_default) {
                $this->dropOtherDefaults($tenant, $template);
            }

            return $template;
        });
    }

    /**
     * @param  array{type?: string, name?: string, body?: string, is_default?: bool}  $attributes
     */
    public function update(DocumentTemplate $template, array $attributes): DocumentTemplate
    {
        return DB::transaction(function () use ($template, $attributes): DocumentTemplate {
            $template->update($attributes);

            if ($template->is_default) {
                $this->dropOtherDefaults($template->tenant, $template);
            }

            return $template;
        });
    }

    /**
     * Deleting is allowed even when documents refer to the template (spec §4.3:
     * `template_id` is nullable with nullOnDelete — see DECISIONS), the
     * generated documents keep their numbers and files.
     */
    public function delete(DocumentTemplate $template): void
    {
        $template->delete();
    }

    /**
     * One default per type: the previous default loses the mark.
     */
    protected function dropOtherDefaults(Tenant $tenant, DocumentTemplate $template): void
    {
        DocumentTemplate::query()
            ->where('tenant_id', $tenant->id)
            ->where('type', $template->type)
            ->whereKeyNot($template->id)
            ->update(['is_default' => false]);
    }
}
