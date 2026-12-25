<?php

namespace App\Crm\Models;

use App\Crm\Enums\CaseContactRole;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\Pivot;

class CaseContact extends Pivot
{
    protected $table = 'case_contacts';

    // AURIC-363: Werte von vor der Normalisierung werden ohne Migration gelesen; 'primary' ist nur, was der Index dafür hält.
    protected function role(): Attribute
    {
        return Attribute::get(function (?string $value) {
            if ($value === null) {
                return null;
            }

            $role = CaseContactRole::normalize($value);

            return $role === CaseContactRole::Primary->value && $value !== $role ? $value : $role;
        });
    }
}
