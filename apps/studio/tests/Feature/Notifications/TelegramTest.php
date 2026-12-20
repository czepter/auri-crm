<?php

use App\Automation\Notifications\AutomationReminder;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Task;
use App\Crm\Notifications\Studio\TasksDue;
use App\Engagement\Actions\StartThread;
use App\Engagement\Notifications\Studio\ClientMessagePosted;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Models\User;
use App\Notifications\Data\TelegramMessage;
use App\Notifications\Enums\NotificationMode;
use App\Notifications\Enums\TelegramEvent;
use App\Notifications\Models\TelegramPending;
use App\Notifications\NotificationService;
use App\Notifications\Support\NotificationPreferences;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::store('redis')->flush();
    config(['services.telegram' => ['bot_token' => 'T0KEN', 'bot_username' => 'auri_bot', 'webhook_secret' => 'geheim']]);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
});

function linkedStaff(StaffRole $role = StaffRole::Manager): User
{
    $user = staffMember($role);
    $user->forceFill(['telegram_chat_id' => 4711])->save();

    return $user;
}

function startUpdate(string $text, string $secret = 'geheim')
{
    return test()->postJson('/telegram/webhook', [
        'message' => ['text' => $text, 'chat' => ['id' => 99], 'from' => ['username' => 'anna']],
    ], ['X-Telegram-Bot-Api-Secret-Token' => $secret]);
}

function telegramTexts(): array
{
    return Http::recorded()->map(fn (array $pair) => $pair[0]->data()['text'])->values()->all();
}

it('rejects the webhook without the secret', function () {
    startUpdate('/start abc', 'falsch')->assertForbidden();

    config(['services.telegram.webhook_secret' => null]);
    startUpdate('/start abc', '')->assertForbidden();
    Http::assertNothingSent();
});

it('links the chat for a valid token and refuses an expired one', function () {
    $user = staffMember();
    $expired = staffMember();
    $user->forceFill(['telegram_link_token' => hash('sha256', 'frisch'), 'telegram_link_expires_at' => now()->addMinutes(5)])->save();
    $expired->forceFill(['telegram_link_token' => hash('sha256', 'alt'), 'telegram_link_expires_at' => now()->subMinute()])->save();

    startUpdate('/start alt')->assertNoContent();
    expect($expired->refresh()->telegram_chat_id)->toBeNull();

    startUpdate('/start frisch')->assertNoContent();

    expect($user->refresh())
        ->telegram_chat_id->toBe(99)
        ->telegram_username->toBe('anna')
        ->telegram_link_token->toBeNull();
    expect(telegramTexts())->toContain('Mit Auri CRM verknüpft.');
});

it('sends a client reply to linked staff with the case name and never the message', function () {
    linkedStaff();
    staffMember();
    $case = ClientCase::factory()->create(['name' => 'Hochzeit Meier']);

    app(StartThread::class)($case, Contact::factory()->create(), 'Frage', 'Meine Telefonnummer ist 0151 123456');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request['chat_id'] === 4711
        && str_contains($request['text'], '<b>Kundenantwort eingegangen</b>')
        && str_contains($request['text'], 'Hochzeit Meier')
        && str_contains($request['text'], 'In Auri öffnen')
        && ! str_contains($request['text'], '0151'));
});

it('never reaches a contact', function () {
    $notice = new AutomationReminder('Betreff', 'Text', telegram: new TelegramMessage(TelegramEvent::Escalation, 'Betreff', null, url('/')));
    $contact = Contact::factory()->create();

    app(NotificationService::class)->send($contact, $notice);

    Http::assertNothingSent();
});

it('sends nothing for an event the studio switched off', function () {
    linkedStaff();
    app(UpdateStudioSetting::class)('telegram_events', ['reply' => ['on' => false, 'when' => 'immediate']]);

    app(StartThread::class)(null, Contact::factory()->create(), 'Frage', 'Hallo');

    Http::assertNothingSent();
});

it('sends nothing where the person set the event to off', function () {
    $user = linkedStaff();
    app(NotificationPreferences::class)->setMode($user, ClientMessagePosted::class, NotificationMode::Off);

    app(StartThread::class)(null, Contact::factory()->create(), 'Frage', 'Hallo');

    Http::assertNothingSent();
});

it('sends nothing while the bot token is empty', function () {
    linkedStaff();
    config(['services.telegram.bot_token' => '']);

    app(StartThread::class)(null, Contact::factory()->create(), 'Frage', 'Hallo');

    Http::assertNothingSent();
});

it('bundles hourly events and sends one message per person', function () {
    $user = linkedStaff();
    $case = ClientCase::factory()->create(['name' => 'Meier']);
    $task = Task::factory()->create(['case_id' => $case->id, 'title' => 'Galerie liefern', 'due_on' => now()->toDateString()]);

    app(NotificationService::class)->send($user, new TasksDue(collect([$task])));
    app(NotificationService::class)->send($user, new TasksDue(collect([$task, $task])));

    Http::assertNothingSent();
    expect(TelegramPending::query()->count())->toBe(2);

    $this->artisan('telegram:send-bundles')->assertSuccessful();

    Http::assertSentCount(1);
    expect(telegramTexts()[0])->toContain('<b>3 Aufgaben fällig</b>')->toContain('Meier — Galerie liefern');
    expect(TelegramPending::query()->count())->toBe(0);
});

it('lets everyone link and unlink their own account through a short-lived link', function () {
    $user = staffMember(StaffRole::Contributor);

    $this->actingAs($user, 'staff')->post('/einstellungen/telegram/verbinden')->assertRedirect();

    $link = session('telegram_link');
    expect($link)->toStartWith('https://t.me/auri_bot?start=');
    $token = substr($link, strlen('https://t.me/auri_bot?start='));
    expect($user->refresh()->telegram_link_token)->toBe(hash('sha256', $token))
        ->and($user->telegram_link_expires_at->isBetween(now()->addMinutes(9), now()->addMinutes(10)))->toBeTrue();

    $this->actingAs($user, 'staff')->get('/einstellungen/telegram')->assertInertia(fn ($page) => $page
        ->component('Settings/Telegram')
        ->where('people.0.status', 'pending')
        ->where('canEdit', false));

    $user->forceFill(['telegram_chat_id' => 4711])->save();
    TelegramPending::create(['user_id' => $user->id, 'event' => 'tasks', 'title' => 'Aufgabe fällig', 'url' => url('/')]);

    $this->actingAs($user, 'staff')->delete('/einstellungen/telegram')->assertRedirect();

    expect($user->refresh()->telegram_chat_id)->toBeNull()
        ->and(TelegramPending::query()->count())->toBe(0);
});

it('lets only the owner change the events', function () {
    $events = collect(TelegramEvent::cases())->mapWithKeys(fn (TelegramEvent $event) => [$event->value => ['on' => false, 'when' => 'immediate']])->all();

    $this->actingAs(staffMember(StaffRole::Manager), 'staff')->patch('/einstellungen/telegram', ['events' => $events])->assertNotFound();
    expect(StudioSettings::current()->telegramEvent(TelegramEvent::Tasks))->toBe(['on' => true, 'when' => 'hourly']);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->patch('/einstellungen/telegram', ['events' => $events])->assertRedirect();
    expect(StudioSettings::current()->telegramEvent(TelegramEvent::Tasks))->toBe(['on' => false, 'when' => 'immediate']);
});

it('shows the page as not set up and refuses a link without a bot token', function () {
    config(['services.telegram.bot_token' => null]);
    $user = staffMember(StaffRole::Admin);

    $this->actingAs($user, 'staff')->get('/einstellungen/telegram')->assertInertia(fn ($page) => $page->where('enabled', false));
    $this->actingAs($user, 'staff')->post('/einstellungen/telegram/verbinden')->assertNotFound();

    expect($user->refresh()->telegram_link_token)->toBeNull();
});
