<?php

namespace App\Gallery\Http\Controllers;

use App\Gallery\Actions\PublishGallery;
use App\Gallery\Actions\WithdrawGallery;
use App\Gallery\Models\Gallery;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class GalleryPublicationController extends Controller
{
    /**
     * Mails only when the send dialog posted a subject: a gallery without
     * a primary contact is published straight from Record.vue's button.
     */
    public function store(Request $request, Gallery $gallery, PublishGallery $publish): RedirectResponse
    {
        $this->authorize('publish', $gallery);

        $validated = $request->validate([
            'subject' => ['nullable', 'string', 'max:255'],
            'message' => ['nullable', 'string'],
            'include_password' => ['sometimes', 'boolean'],
            'album_reminder_after_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        if (array_key_exists('album_reminder_after_days', $validated)) {
            $gallery->update(['album_reminder_after_days' => $validated['album_reminder_after_days']]);
        }

        $subject = filled($validated['subject'] ?? null)
            ? $validated['subject']
            : (filled($validated['message'] ?? null) ? ($gallery->title ?: __('gallery.published_subject')) : null);

        $publish->announce($gallery, auth('staff')->user(), $subject, $validated['message'] ?? null, $request->boolean('include_password'));

        return back()->with('status', __(filled($subject) ? 'gallery.mail_sent' : 'gallery.published'));
    }

    public function destroy(Gallery $gallery, WithdrawGallery $withdraw): RedirectResponse
    {
        $this->authorize('publish', $gallery);

        $withdraw($gallery, auth('staff')->user());

        return back()->with('status', __('gallery.withdrawn'));
    }
}
