<?php

namespace App\Crm\Enums;

enum ConsentSource: string implements HasLabel
{
    case InquiryForm = 'inquiry_form';
    case Studio = 'studio';
    case UnsubscribeLink = 'unsubscribe_link';

    public function label(): string
    {
        return match ($this) {
            self::InquiryForm => 'Anfrageformular',
            self::Studio => 'vom Studio eingetragen',
            self::UnsubscribeLink => 'Abmeldelink',
        };
    }
}
