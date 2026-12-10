<?php

use App\Support\TenantContext;

if (! function_exists('term')) {
    /**
     * The industry name of a concept (spec §4.4) of the active workspace:
     * `term('product', 'Изделие')`. Without the active workspace or without
     * the dictionary entry — the fallback.
     */
    function term(string $key, string $fallback): string
    {
        return app(TenantContext::class)->tenant()?->term($key, $fallback) ?? $fallback;
    }
}
