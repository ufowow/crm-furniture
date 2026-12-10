<?php

namespace App\Services;

use App\Models\Material;
use App\Models\Operation;
use App\Models\PriceChange;
use App\Support\AuditLogger;
use Illuminate\Database\Eloquent\Model;

/**
 * The journal of the price changes (spec §5 rule 7, addendum №1 §2.4): every
 * actual change of a material or an operation price writes a `price_changes`
 * row and an audit entry — with the source («manual» by hand, «receipt» by
 * the last purchase) and the author.
 */
class PriceChangeService
{
    public function __construct(protected AuditLogger $audit) {}

    /**
     * Changes the price of the reference and records the change. Nothing is
     * written when the value does not change (the same price is not an
     * event).
     */
    public function apply(Model $entity, int $newPrice, string $source, ?int $userId): void
    {
        $oldPrice = (int) $entity->price;

        if ($newPrice === $oldPrice) {
            return;
        }

        $entity->update(['price' => $newPrice]);

        $this->record($entity, $oldPrice, $newPrice, $source, $userId);
    }

    /**
     * The journal row and the audit entry of an already made change.
     */
    public function record(Model $entity, int $oldPrice, int $newPrice, string $source, ?int $userId): void
    {
        if ($oldPrice === $newPrice) {
            return;
        }

        PriceChange::create([
            'entity_type' => $entity instanceof Material ? PriceChange::ENTITY_MATERIAL : PriceChange::ENTITY_OPERATION,
            'entity_id' => $entity->getKey(),
            'old_price' => $oldPrice,
            'new_price' => $newPrice,
            'source' => $source,
            'changed_at' => now(),
            'changed_by' => $userId,
        ]);

        $this->audit->log($this->actionOf($entity), $this->entityOf($entity), (int) $entity->getKey(), [
            'name' => $entity->name,
            'price' => ['old' => $oldPrice, 'new' => $newPrice],
            'source' => $source,
        ]);
    }

    protected function actionOf(Model $entity): string
    {
        return $this->entityOf($entity).'.price_changed';
    }

    protected function entityOf(Model $entity): string
    {
        return $entity instanceof Operation ? PriceChange::ENTITY_OPERATION : PriceChange::ENTITY_MATERIAL;
    }
}
