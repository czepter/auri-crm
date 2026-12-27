<?php

namespace App\Notifications\Contracts;

use App\Notifications\Data\TelegramMessage;

/** A notification that can name `telegram` in via(); null sends nothing. */
interface ReachesTelegram
{
    public function telegram(): ?TelegramMessage;
}
