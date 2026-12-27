<?php

namespace App\Crm\Support;

use App\Crm\Models\Contact;

final class UnsubscribeLink
{
    public static function token(Contact $contact): string
    {
        return hash_hmac('sha256', 'portal.unsubscribe:'.$contact->public_id, (string) config('app.key'));
    }

    public static function valid(Contact $contact, ?string $token): bool
    {
        return is_string($token) && $token !== '' && hash_equals(self::token($contact), $token);
    }

    public static function path(Contact $contact): string
    {
        return "/abmelden/{$contact->public_id}?signature=".self::token($contact);
    }

    public static function for(Contact $contact): string
    {
        return rtrim((string) config('portal.url'), '/').self::path($contact);
    }
}
