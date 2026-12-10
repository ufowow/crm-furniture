<?php

namespace Tests\Feature\Industry;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * The terminology dictionary (spec §4.4): the workspace name of a concept in
 * tenants.settings, the fallback for the missing entries.
 */
class TerminologyTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    public function test_term_returns_the_dictionary_entry(): void
    {
        [$user, $tenant] = $this->createWorkspace();

        $tenant->update(['settings' => ['terminology' => ['product' => 'Услуга', 'order' => 'Заказ-наряд']]]);

        $this->assertSame('Услуга', $tenant->term('product', 'Изделие'));
        $this->assertSame('Заказ-наряд', $tenant->term('order', 'Заказ'));
    }

    public function test_term_falls_back_without_a_dictionary_entry(): void
    {
        [$user, $tenant] = $this->createWorkspace();

        // No terminology at all.
        $this->assertSame('Изделие', $tenant->term('product', 'Изделие'));

        // An empty entry falls back too.
        $tenant->update(['settings' => ['terminology' => ['product' => '']]]);
        $this->assertSame('Изделие', $tenant->term('product', 'Изделие'));
    }

    public function test_helper_uses_the_active_workspace(): void
    {
        [$user, $tenant] = $this->createWorkspace();

        $tenant->update(['settings' => ['terminology' => ['order' => 'Заказ-наряд']]]);
        $this->setTenantContext($user, $tenant);

        $this->assertSame('Заказ-наряд', term('order', 'Заказ'));
    }

    public function test_helper_falls_back_without_the_active_workspace(): void
    {
        $this->assertSame('Изделие', term('product', 'Изделие'));
    }
}
