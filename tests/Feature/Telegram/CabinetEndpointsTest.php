<?php

namespace Tests\Feature\Telegram;

use App\Models\Notification;
use App\Models\NotificationPref;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\Concerns\CreatesWorkspace;
use Tests\Support\FakeTelegramTransport;
use Tests\TestCase;

/**
 * The cabinet endpoints of the notifications (spec §15.4, §15.5, §15.7):
 * the issue of the one-time link, the unlinking, the subscription modes and
 * the journal «why a message did not come». The screens — the stage 8B.
 */
class CabinetEndpointsTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    protected FakeTelegramTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = new FakeTelegramTransport;
        $this->app->instance(\App\Services\Telegram\TelegramTransport::class, $this->transport);

        Config::set('services.telegram.bot_username', 'ceh_uchet_bot');
    }

    public function test_the_link_route_issues_a_fresh_one_time_link(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $response = $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id])
            ->postJson('/telegram/link');

        $response->assertCreated()->assertJsonPath('data.link_url', fn ($url) => str_starts_with((string) $url, 'https://t.me/ceh_uchet_bot?start='));
    }

    public function test_the_link_route_answers_503_without_the_bot_username(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        Config::set('services.telegram.bot_username', '');

        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id])
            ->postJson('/telegram/link')
            ->assertStatus(503);
    }

    public function test_the_unlink_route_clears_the_chat(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '777']);

        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id])
            ->deleteJson('/telegram/link')
            ->assertOk()
            ->assertJsonPath('data.linked', false);

        $this->assertNull($owner->refresh()->telegram_chat_id);
    }

    public function test_the_prefs_screen_gives_the_chat_and_the_link_and_the_modes(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '777']);

        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id])
            ->getJson('/notification-prefs')
            ->assertOk()
            ->assertJsonPath('data.telegram_chat_id', '777');

        $events = $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id])
            ->getJson('/notification-prefs')->json('data.events');

        // The dots are inside the keys of the events («order.created»).
        $this->assertSame('instant', $events['order.created']['mode']);
        $this->assertSame('digest', $events['stock.low']['mode']);
        $this->assertSame(['finance.view_profit'], $events['order.margin_low']['permissions']);
    }

    public function test_the_prefs_update_saves_the_mode_of_the_event(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id])
            ->patchJson('/notification-prefs', ['event_code' => 'order.created', 'mode' => 'off'])
            ->assertOk()
            ->assertJsonPath('data.mode', 'off');

        $this->assertDatabaseHas('notification_prefs', [
            'user_id' => $owner->id,
            'tenant_id' => $tenant->id,
            'event_code' => 'order.created',
            'mode' => NotificationPref::MODE_OFF,
        ]);
    }

    public function test_the_prefs_update_rejects_the_unknown_event_and_mode(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id])
            ->patchJson('/notification-prefs', ['event_code' => 'digest.weekly', 'mode' => 'off'])
            ->assertStatus(422);

        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id])
            ->patchJson('/notification-prefs', ['event_code' => 'order.created', 'mode' => 'daily'])
            ->assertStatus(422);
    }

    public function test_the_journal_shows_the_records_of_the_workspace_for_the_admin(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        $member = $this->memberWithRole($tenant, ['orders.view' => 'all']);
        $member->update(['telegram_chat_id' => '200']);

        app(\App\Services\NotificationService::class)
            ->notify($tenant, 'order.created', ['number' => '000001']);

        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id])
            ->getJson('/notifications')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        // The statuses of the records for the screen of the journal (the
        // latest first).
        $records = $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id])
            ->getJson('/notifications')->json('data');

        $this->assertSame(['user_id' => $member->id, 'event_code' => 'order.created', 'status' => Notification::STATUS_PENDING], [
            'user_id' => $records[0]['user_id'],
            'event_code' => $records[0]['event_code'],
            'status' => $records[0]['status'],
        ]);
    }

    public function test_the_journal_of_the_member_shows_his_records_only(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        $member = $this->memberWithRole($tenant, ['orders.view' => 'all']);
        $member->update(['telegram_chat_id' => '200']);

        app(\App\Services\NotificationService::class)
            ->notify($tenant, 'order.created', ['number' => '000001']);

        $this->actingAs($member)->withSession(['tenant_id' => $tenant->id])
            ->getJson('/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }
}
