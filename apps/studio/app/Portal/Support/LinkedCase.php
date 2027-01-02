<?php

namespace App\Portal\Support;

use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\FormInstance;
use App\Crm\Models\Voucher;
use Inertia\Inertia;

/**
 * What a mail link opens where the portal itself does not show it: the one
 * quote, questionnaire or invoice, asked again on every request and never by share_token.
 */
final class LinkedCase
{
    public static function for(ClientDeepLink $link, DeepLinkTarget $target): ClientCase
    {
        $case = $link->case;
        $scope = session('portal_scope_case');

        abort_unless(
            auth('portal')->id() === $link->contact_id
            && $link->target === $target
            && $link->isStillAddressed()
            && $link->contact->cases()->whereKey($link->case_id)->wherePivot('role', '!=', Voucher::RECIPIENT_ROLE)->exists()
            && ($scope === null || $scope === $case->public_id),
            404,
        );

        if ($link->expires_at->isPast()) {
            session()->put('portal_renew_link', $link->id);
            $request = request();

            abort(
                $request->expectsJson() && ! $request->header('X-Inertia')
                    ? response()->json(['message' => __('portal.link_dead'), 'redirect' => '/link/abgelaufen'], 403)
                    : Inertia::location('/link/abgelaufen')
            );
        }

        return $case;
    }

    public static function questionnaire(ClientDeepLink $link): FormInstance
    {
        return FormInstance::query()->shared()
            ->where('case_id', self::for($link, DeepLinkTarget::Questionnaire)->id)
            ->where('public_id', $link->target_id)
            ->firstOrFail();
    }
}
