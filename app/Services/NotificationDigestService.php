<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Tenant;
use App\Support\NotificationEvents;
use App\Support\TenantSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The morning block of the scheduler (spec §15.2, §15.7.4): `order.overdue`
 * — instant, once a day (the dedup key with the date), and `digest.daily` —
 * one message: created and shipped yesterday, the orders due today and the
 * count of the materials below the minimum. The money of the digest goes
 * only to the users with a financial right (§15.1.4).
 */
class NotificationDigestService
{
    public function __construct(
        protected NotificationService $notifications,
        protected OrderService $orders,
        protected StockService $stock,
        protected TenantSettings $settings,
    ) {}

    /**
     * The morning block of one workspace; the dedup keys with the local date
     * keep the second run of the same morning quiet (§15.7 idempotency).
     */
    public function dispatchMorning(Tenant $tenant): void
    {
        $now = $this->settings->now($tenant);
        $date = $now->toDateString();

        foreach ($this->overdueOrders($tenant, $now) as $order) {
            $this->notifications->notify(
                $tenant,
                NotificationEvents::ORDER_OVERDUE,
                [
                    'number' => $order->number,
                    'client' => (string) ($order->client?->name ?? '—'),
                    'due_date' => $this->formatDate($order->due_date),
                ],
                dedupKey: 'order.overdue:'.$order->id.':'.$date,
                url: $this->orderUrl($order),
            );
        }

        $created = $this->createdYesterday($tenant, $now);
        $shipped = $this->shippedYesterday($tenant, $now);
        $lowMaterials = $this->stock->lowMaterials($tenant)->count();

        $payload = [
            'date' => $this->formatDate($now->toDateString()),
            'created_yesterday' => (string) $created,
            'shipped_yesterday' => (string) $shipped,
            'due_today' => $this->dueToday($tenant, $now),
            'low_materials' => (string) $lowMaterials,
        ];

        $yesterday = $this->report($tenant, $now);

        $this->notifications->notifyDigest(
            $tenant,
            $payload,
            $payload + [
                'revenue_yesterday' => $this->formatMoney($yesterday['revenue']),
                'profit_yesterday' => $this->formatMoney($yesterday['profit']),
            ],
            dedupKey: 'digest.daily:'.$tenant->id.':'.$date,
        );
    }

    /**
     * The term has passed and the order is not in a final status (§15.2).
     *
     * @return Collection<int, Order>
     */
    protected function overdueOrders(Tenant $tenant, Carbon $now): Collection
    {
        return Order::query()
            ->where('tenant_id', $tenant->id)
            ->whereDate('due_date', '<', $now->toDateString())
            ->whereHas('status', fn ($query) => $query->where('is_final', false))
            ->orderBy('number')
            ->get();
    }

    /**
     * The orders due today and not final yet — the lines of the digest.
     *
     * @return list<string>
     */
    protected function dueToday(Tenant $tenant, Carbon $now): array
    {
        return Order::query()
            ->where('tenant_id', $tenant->id)
            ->whereDate('due_date', $now->toDateString())
            ->whereHas('status', fn ($query) => $query->where('is_final', false))
            ->orderBy('number')
            ->get()
            ->map(fn (Order $order) => '№'.$order->number.($order->client?->name !== null ? ' — '.$order->client->name : ''))
            ->all();
    }

    protected function createdYesterday(Tenant $tenant, Carbon $now): int
    {
        [$from, $to] = $this->yesterdayBorders($now);

        return Order::query()->where('tenant_id', $tenant->id)->whereBetween('created_at', [$from, $to])->count();
    }

    /**
     * «Отгружено за вчера»: the orders standing in a final status that
     * changed yesterday. There is no history of the transitions — the time
     * of the last change of the order is the closest proxy (see DECISIONS).
     */
    protected function shippedYesterday(Tenant $tenant, Carbon $now): int
    {
        [$from, $to] = $this->yesterdayBorders($now);

        return Order::query()
            ->where('tenant_id', $tenant->id)
            ->whereHas('status', fn ($query) => $query->where('is_final', true))
            ->whereBetween('updated_at', [$from, $to])
            ->count();
    }

    /** @return array{revenue: int, profit: int} */
    protected function report(Tenant $tenant, Carbon $now): array
    {
        [$from, $to] = $this->yesterdayBorders($now);
        $summary = app(ReportService::class)->summary($tenant, $from, $to);

        return ['revenue' => $summary['revenue'], 'profit' => $summary['profit']];
    }

    /**
     * The borders of yesterday in the workspace time zone, in the base time
     * zone for the comparison with `created_at`.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function yesterdayBorders(Carbon $now): array
    {
        $yesterday = $now->copy()->subDay()->startOfDay();

        return [
            $this->utc($yesterday),
            $this->utc($yesterday->copy()->endOfDay()),
        ];
    }

    protected function orderUrl(Order $order): string
    {
        return route('orders.show', $order);
    }

    protected function formatDate(?string $date): string
    {
        return Carbon::parse((string) $date)->format('d.m');
    }

    /** Kopecks → «12 400 ₽». */
    protected function formatMoney(int $kopecks): string
    {
        return number_format($kopecks / 100, 0, ',', ' ').' ₽';
    }

    protected function utc(Carbon $date): Carbon
    {
        return $date->copy()->timezone(config('app.timezone'));
    }
}
