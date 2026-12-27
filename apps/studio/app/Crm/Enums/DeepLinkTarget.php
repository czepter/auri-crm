<?php

namespace App\Crm\Enums;

enum DeepLinkTarget: string
{
    case Quote = 'quote';
    case Questionnaire = 'questionnaire';
    case Message = 'message';
    case Invoice = 'invoice';
    case Gallery = 'gallery';
}
