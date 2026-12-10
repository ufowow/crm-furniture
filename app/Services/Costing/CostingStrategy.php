<?php

namespace App\Services\Costing;

use App\Models\Material;

/**
 * The way the write-off price of a material is determined (addendum №1 §2.6).
 * The replacement point of the MVP: «current price» today, batches (FIFO) or
 * an average price tomorrow — the tables do not change, every write-off keeps
 * its `unit_cost` in `stock_movements`.
 */
interface CostingStrategy
{
    /**
     * The write-off price of one unit of the material at the current moment,
     * kopecks.
     */
    public function unitPrice(Material $material): int;
}
