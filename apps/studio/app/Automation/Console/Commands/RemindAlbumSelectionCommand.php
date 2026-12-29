<?php

namespace App\Automation\Console\Commands;

use App\Automation\Actions\DraftAlbumSelectionReminders;
use Illuminate\Console\Command;

class RemindAlbumSelectionCommand extends Command
{
    protected $signature = 'galleries:remind-album-selection';

    protected $description = 'Creates inbox reminder drafts for published galleries whose album selection is still open.';

    public function handle(DraftAlbumSelectionReminders $draft): int
    {
        $this->info(($draft)().' Entwürfe angelegt.');

        return self::SUCCESS;
    }
}
