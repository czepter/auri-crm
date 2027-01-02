<?php

namespace App\Portal\Screens;

use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\FormInstance;
use App\Payments\Models\Invoice;
use App\Portal\Support\PortalSettings;

/**
 * Where a deep link lands, worked out when it is opened and not when it was
 * sent: a quote revised since the mail went out opens as the current one.
 */
final class DeepLinkDestination
{
    public static function path(ClientDeepLink $link): string
    {
        $case = $link->case;
        $contact = $link->contact;
        $visible = $contact->visibleProjects()->whereKey($case->id)->exists();
        $fallback = $visible ? "/projekte/{$case->public_id}" : '/';
        $settings = app(PortalSettings::class);

        return match ($link->target) {
            DeepLinkTarget::Quote => self::quote($link, $visible, $fallback),
            DeepLinkTarget::Questionnaire => self::questionnaire($link, $visible) ?? $fallback,
            DeepLinkTarget::Message => $settings->messagingEnabled($contact) ? '/nachrichten' : $fallback,
            DeepLinkTarget::Invoice => self::invoice($link, $visible) ?? $fallback,
            DeepLinkTarget::Gallery => "/galerien/{$link->target_id}",
        };
    }

    private static function invoice(ClientDeepLink $link, bool $visible): ?string
    {
        if (! Invoice::query()->own()->where('case_id', $link->case_id)->where('public_id', $link->target_id)->exists()) {
            return null;
        }

        return $visible && app(PortalSettings::class)->paymentStatusEnabled($link->contact)
            ? "/projekte/{$link->case->public_id}/zahlungen/{$link->target_id}"
            : "/link/{$link->public_id}/rechnung";
    }

    private static function quote(ClientDeepLink $link, bool $visible, string $fallback): string
    {
        if ($visible) {
            return "/projekte/{$link->case->public_id}/angebot";
        }

        return $link->case->latestQuote()->exists() ? "/link/{$link->public_id}/angebot" : $fallback;
    }

    private static function questionnaire(ClientDeepLink $link, bool $visible): ?string
    {
        $form = FormInstance::query()->shared()
            ->where('case_id', $link->case_id)
            ->where('public_id', $link->target_id)
            ->first();

        if ($form === null) {
            return null;
        }

        return $visible
            ? "/projekte/{$link->case->public_id}/fragebogen/{$form->public_id}"
            : "/link/{$link->public_id}/fragebogen";
    }
}
