<?php

namespace App\Crm\Actions;

use App\Crm\Data\IssuedDeepLink;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Contact;
use App\Support\AuditLogger;

class IssueClientDeepLink
{
    public function __invoke(Contact $contact, ClientCase $case, DeepLinkTarget $target, ?string $targetId = null): IssuedDeepLink
    {
        $token = bin2hex(random_bytes(32));

        $link = ClientDeepLink::create([
            'contact_id' => $contact->id,
            'case_id' => $case->id,
            'target' => $target->value,
            'target_id' => $targetId,
            'token_hash' => ClientDeepLink::hash($token),
            'email_hash' => ClientDeepLink::emailHash((string) $contact->email),
            'expires_at' => ClientDeepLink::expiryFor($target, $case),
        ]);

        AuditLogger::record(
            event: 'portal.deep_link_issued',
            context: ['contact' => $contact->public_id, 'target' => $target->value],
            subject: $link->public_id,
            projectId: $case->id,
        );

        // After the '#': a fragment never leaves the browser, so the token
        // reaches no access log, no error report's request URL and no Referer.
        return new IssuedDeepLink(rtrim(config('portal.url'), '/').'/link#'.$token, $link->expires_at);
    }
}
