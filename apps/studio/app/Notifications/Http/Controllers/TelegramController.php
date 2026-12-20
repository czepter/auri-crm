<?php

namespace App\Notifications\Http\Controllers;

use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use App\Models\User;
use App\Notifications\Enums\TelegramEvent;
use App\Notifications\Models\TelegramPending;
use App\Notifications\Support\TelegramClient;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Everyone connects their own Telegram; only the owner picks the events. */
class TelegramController extends Controller
{
    public function show(Request $request, TelegramClient $client): Response
    {
        $me = $request->user('staff');
        $settings = StudioSettings::current();

        return Inertia::render('Settings/Telegram', [
            'enabled' => $client->enabled(),
            'link' => $request->session()->get('telegram_link'),
            'canEdit' => $me->role === StaffRole::Admin,
            'people' => User::query()->orderBy('name')->get()->map(fn (User $user) => [
                'id' => $user->public_id,
                'name' => $user->name,
                'roleLabel' => $user->role->label(),
                'username' => $user->telegram_username,
                'self' => $user->is($me),
                'status' => match (true) {
                    $user->telegram_chat_id !== null => 'connected',
                    $user->telegram_link_expires_at?->isFuture() => 'pending',
                    default => 'none',
                },
            ])->all(),
            'events' => collect(TelegramEvent::cases())
                ->map(fn (TelegramEvent $event) => ['key' => $event->value, ...$settings->telegramEvent($event)])
                ->all(),
        ]);
    }

    public function connect(Request $request, TelegramClient $client): RedirectResponse
    {
        abort_unless($client->enabled(), 404);

        $token = Str::random(32);

        $request->user('staff')->forceFill([
            'telegram_link_token' => hash('sha256', $token),
            'telegram_link_expires_at' => now()->addMinutes(10),
        ])->save();

        return back()->with('telegram_link', 'https://t.me/'.config('services.telegram.bot_username').'?start='.$token);
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $me = $request->user('staff');

        $me->forceFill([
            'telegram_chat_id' => null,
            'telegram_username' => null,
            'telegram_link_token' => null,
            'telegram_link_expires_at' => null,
        ])->save();

        TelegramPending::query()->where('user_id', $me->getKey())->delete();

        return back();
    }

    public function update(Request $request, UpdateStudioSetting $setting): RedirectResponse
    {
        abort_unless($request->user('staff')->role === StaffRole::Admin, 404);

        $rules = [];

        foreach (TelegramEvent::cases() as $event) {
            $rules["events.{$event->value}.on"] = ['required', 'boolean'];
            $rules["events.{$event->value}.when"] = ['required', Rule::in(['immediate', 'hourly'])];
        }

        $events = $request->validate($rules)['events'];

        $setting('telegram_events', collect(TelegramEvent::cases())->mapWithKeys(fn (TelegramEvent $event) => [
            $event->value => ['on' => (bool) $events[$event->value]['on'], 'when' => $events[$event->value]['when']],
        ])->all(), $request->user('staff'));

        return back();
    }
}
