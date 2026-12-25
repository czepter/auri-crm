<?php

namespace App\Crm\Enums;

use App\Crm\Models\ProjectType;

/**
 * AURIC-344: where a project's title came from. The two automatic shapes
 * name a person, so erasing that person rebuilds them from whoever is left;
 * a title the studio wrote is the studio's and stays. Null on the column is
 * a project from before the origin was stored.
 */
enum CaseNameOrigin: string
{
    /** "Name — Projektart", the capture form's proposal. */
    case ContactAndType = 'contact_type';

    /** The bare name a web-form inquiry gets when nobody gave it a title. */
    case Contact = 'contact';

    case Studio = 'studio';

    /** The one place an automatic title is built. Null where it is not automatic. */
    public function compose(string $who, ?ProjectType $type): ?string
    {
        return match ($this) {
            self::ContactAndType => $type === null ? null : "{$who} — {$type->name}",
            self::Contact => $who,
            self::Studio => null,
        };
    }

    /** Which automatic shape $name has, for this person and type; Studio for any other. */
    public static function of(string $name, string $who, ?ProjectType $type): self
    {
        foreach ([self::ContactAndType, self::Contact] as $origin) {
            if ($origin->compose($who, $type) === $name) {
                return $origin;
            }
        }

        return self::Studio;
    }
}
