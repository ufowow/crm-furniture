<?php

namespace Tests\Feature\Telegram;

use App\Models\Notification;
use App\Models\NotificationPref;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * The screens of the personal cabinet (spec §15.4, §15.5, §15.7): the
 * Telegram status with the link, the subscription modes, the journal of the
 * notifications and the link in the user menu. The JSON endpoints — the
 * stage 8A (CabinetEndpointsTest).
 */
class CabinetScreensTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.telegram.bot_username', 'ceh_uchet_bot');
    }

    /** One record of the journal for the assertions of the screen. */
    protected function createNotification($tenant, $user, string $status, ?string $error = null): Notification
    {
        return Notification::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'event_code' => 'order.created',
            'status' => $status,
            'scheduled_at' => now(),
            'sent_at' => $status === Notification::STATUS_SENT ? now() : null,
            'attempts' => $status === Notification::STATUS_FAILED ? 3 : 0,
            'last_error' => $error,
        ]);
    }

    public function test_the_cabinet_screen_shows_the_link_status_and_the_subscriptions(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '123456789']);

        $response = $this->actAsMember($owner, $tenant)->get('/notification-prefs');

        $response->assertOk()
            // The chat is linked: the masked id and the unlink button.
            ->assertSee('••• 6789')
            ->assertSee('Отвязать')
            // The journal of the sending is open to everyone, «all workspaces» — to the admin.
            ->assertSee('Журнал отправки')
            ->assertSee('все мастерские')
            // The events of the catalog with the select of the mode.
            ->assertSee('Заказ создан')
            ->assertSee('Материал заканчивается')
            ->assertSee('name="prefs[order.created]"', false)
            // The defaults of the catalog: instant for the orders, digest for the stock.
            ->assertSee('<option value="digest" selected>В дайджесте</option>', false)
            ->assertSee('С 21:00 до 08:00 сообщения откладываются до утра');

        // The page view does not issue a link — it comes only from POST.
        $response->assertDontSee('t.me/ceh_uchet_bot');
    }

    public function test_the_connect_button_asks_the_link_and_shows_it(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->post('/telegram/link')
            ->assertRedirect();

        $this->actAsMember($owner, $tenant)->get('/notification-prefs')
            ->assertOk()
            // The fresh one-time link (15 minutes) — clickable on the screen.
            ->assertSee('https://t.me/ceh_uchet_bot?start=')
            ->assertSee('Привязка действует 15 минут')
            ->assertSee('Подключить Telegram')
            ->assertDontSee('Отвязать');
    }

    public function test_the_screen_says_when_the_bot_is_not_configured(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        Config::set('services.telegram.bot_username', '');

        $this->actAsMember($owner, $tenant)->get('/notification-prefs')
            ->assertOk()
            ->assertSee('Бот не настроен администратором')
            ->assertDontSee('Подключить Telegram');
    }

    public function test_the_mass_update_saves_several_events_at_once(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->patch('/notification-prefs', [
                'prefs' => [
                    'order.created' => NotificationPref::MODE_OFF,
                    'stock.low' => NotificationPref::MODE_INSTANT,
                ],
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Подписки сохранены.');

        $this->assertDatabaseHas('notification_prefs', [
            'user_id' => $owner->id,
            'tenant_id' => $tenant->id,
            'event_code' => 'order.created',
            'mode' => NotificationPref::MODE_OFF,
        ]);
        $this->assertDatabaseHas('notification_prefs', [
            'user_id' => $owner->id,
            'tenant_id' => $tenant->id,
            'event_code' => 'stock.low',
            'mode' => NotificationPref::MODE_INSTANT,
        ]);
    }

    public function test_the_screen_shows_the_saved_mode_overrides(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->patch('/notification-prefs', ['prefs' => ['order.created' => NotificationPref::MODE_OFF]])
            ->assertRedirect();

        $response = $this->actAsMember($owner, $tenant)->get('/notification-prefs');

        // The override of the one event: the select of `order.created` marks «Выкл».
        preg_match(
            '/name="prefs\[order\.created\]".*?<\/select>/s',
            (string) $response->getContent(),
            $matches,
        );

        $this->assertStringContainsString('<option value="off" selected>Выкл</option>', $matches[0] ?? '');
    }

    public function test_the_mass_update_rejects_the_unknown_event_and_mode(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->patchJson('/notification-prefs', ['prefs' => ['bogus.event' => 'off']])
            ->assertStatus(422);

        $this->actAsMember($owner, $tenant)
            ->patchJson('/notification-prefs', ['prefs' => ['order.created' => 'daily']])
            ->assertStatus(422);

        $this->assertDatabaseCount('notification_prefs', 0);
    }

    public function test_the_journal_for_the_admin_shows_the_recipient_and_the_statuses(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        $member = $this->memberWithRole($tenant, ['orders.view' => 'all']);
        $member->update(['telegram_chat_id' => '200']);

        $error = str_repeat('Ошибка доставки. ', 12);

        $this->createNotification($tenant, $owner, Notification::STATUS_SENT);
        $this->createNotification($tenant, $owner, Notification::STATUS_FAILED, $error);
        $this->createNotification($tenant, $member, Notification::STATUS_PENDING);
        $this->createNotification($tenant, $member, Notification::STATUS_SKIPPED);

        $response = $this->actAsMember($owner, $tenant)->get('/notifications');

        $response->assertOk()
            // The admin sees the whole workspace: the column of the recipient.
            ->assertSee('Получатель')
            ->assertSee($member->name)
            // The badges of the four statuses.
            ->assertSee('Отправлено')
            ->assertSee('Ожидает')
            ->assertSee('Ошибка')
            ->assertSee('Пропущено')
            // The cell shows the first ~100 characters, the full error — in the hint.
            ->assertSee(Str::limit($error, 100), false);
    }

    public function test_the_journal_of_the_member_shows_his_records_only(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $owner->update(['telegram_chat_id' => '100']);

        $member = $this->addMember($tenant);
        $member->update(['telegram_chat_id' => '200']);

        $this->createNotification($tenant, $owner, Notification::STATUS_SENT);
        $this->createNotification($tenant, $member, Notification::STATUS_SKIPPED);

        $this->actAsMember($member, $tenant)->get('/notifications')
            ->assertOk()
            // No the right `users.manage`: the column of the recipient is hidden.
            ->assertDontSee('Получатель')
            ->assertDontSee($owner->name)
            ->assertSee('Пропущено')
            ->assertDontSee('Отправлено');
    }

    public function test_the_journal_is_empty_for_a_new_member(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $member = $this->addMember($tenant);

        $this->actAsMember($member, $tenant)->get('/notifications')
            ->assertOk()
            ->assertSee('Уведомлений пока нет');
    }

    public function test_the_cabinet_link_lives_in_the_user_menu_not_in_the_sidebar(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $response = $this->actAsMember($owner, $tenant)->get('/tasks')->assertOk();

        // Two zones of the user (the mobile dropdown and the block near «Профиль»),
        // no third one — the item does not get into the tenant sections of the sidebar.
        $this->assertSame(
            2,
            substr_count((string) $response->getContent(), 'Уведомления'),
        );
    }
}
