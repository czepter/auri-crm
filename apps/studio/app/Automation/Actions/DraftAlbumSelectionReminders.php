<?php

namespace App\Automation\Actions;

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRun;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryVersion;
use App\Models\StudioSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class DraftAlbumSelectionReminders
{
    public function __invoke(): int
    {
        if (StudioSettings::current()->portal_maintenance_enabled) {
            return 0;
        }

        $drafted = 0;

        Gallery::query()
            ->where('is_external', false)
            ->where('view_mode', '!=', 'locked')
            ->whereNull('unpublished_at')
            ->whereNull('album_reminder_sent_at')
            ->where('album_limit', '>', 0)
            ->where('album_reminder_after_days', '>', 0)
            ->whereHas('versions')
            ->whereDoesntHave('lists', fn ($query) => $query
                ->where('is_album', true)
                ->where(fn ($sent) => $sent->whereNotNull('sent_at')->orWhereNotNull('accepted_at')))
            ->with('case')
            ->each(function (Gallery $gallery) use (&$drafted): void {
                if ($gallery->isExpired() || ! $gallery->allows('favorites', true)) {
                    return;
                }

                if ($gallery->case === null || ! $gallery->case->portal_visible) {
                    return;
                }

                $firstPublished = GalleryVersion::query()
                    ->where('gallery_id', $gallery->id)
                    ->min('published_at');

                if ($firstPublished === null) {
                    return;
                }

                $dueAt = CarbonImmutable::parse($firstPublished)->addDays((int) $gallery->album_reminder_after_days);
                if ($dueAt->isFuture()) {
                    return;
                }

                $contact = $gallery->case->primaryContact();
                if ($contact === null || blank($contact->email) || $contact->portal_access_revoked_at !== null) {
                    return;
                }

                DB::transaction(function () use ($gallery, $contact, &$drafted): void {
                    $run = AutomationRun::query()->firstOrCreate(
                        ['idempotency_key' => hash('sha256', "album-selection-reminder|{$gallery->id}")],
                        [
                            'anchorable_type' => $gallery->getMorphClass(),
                            'anchorable_id' => $gallery->id,
                            'fired_at' => now('UTC'),
                            'status' => AutomationRunStatus::AwaitingApproval,
                            'subject' => __('gallery.album_reminder_subject', ['title' => $gallery->title ?? $gallery->case?->name ?? '']),
                            'body' => $this->body($gallery, $contact->name),
                            'contact_ids' => [$contact->id],
                        ],
                    );

                    $gallery->forceFill(['album_reminder_sent_at' => now()])->save();

                    if ($run->wasRecentlyCreated) {
                        $drafted++;
                    }
                });
            });

        return $drafted;
    }

    private function body(Gallery $gallery, ?string $name): string
    {
        $greeting = filled($name) ? "Hallo {$name}," : 'Hallo,';
        $lines = [
            $greeting,
            '',
            __('gallery.album_reminder_intro', ['count' => $gallery->album_limit]),
        ];

        if ($gallery->album_deadline_on !== null) {
            $lines[] = __('gallery.album_reminder_deadline', ['date' => $gallery->album_deadline_on->format('d.m.Y')]);
        }

        $lines[] = '';
        $lines[] = $gallery->signinUrl();

        return implode("\n", $lines);
    }
}
