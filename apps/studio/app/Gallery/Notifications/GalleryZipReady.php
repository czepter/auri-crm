<?php

namespace App\Gallery\Notifications;

use App\Concerns\AppliesStudioMailIdentity;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryDownloadLink;
use App\Notifications\Contracts\IgnoresClientMailSwitch;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Das Archiv steht.
 *
 * Ein Bau über 14 GB dauert Minuten, und niemand sitzt so lange vor einer
 * Seite und lädt neu. Genau dafür wird beim Herunterladen nach einer
 * Adresse gefragt — ohne diese Mail wäre sie eine Erhebung ohne Zweck.
 *
 * Der Link (IssueGalleryDownloadLink) führt auf die Galerie-Adresse und
 * nicht auf ein Band: die Bänder tragen eigene, signierte Adressen, die die
 * Seite bei jedem Aufruf neu ausstellt. Der Mail-Link selbst trägt ein
 * gespeichertes Token mit eigener Gültigkeit — GalleryDownloadLink::
 * VALID_FOR_DAYS — und öffnet allein die Teile seines Archivs, für Gast- und
 * Portal-Bauten gleich.
 */
class GalleryZipReady extends Notification implements IgnoresClientMailSwitch
{
    use AppliesStudioMailIdentity;

    public function __construct(
        private readonly Gallery $gallery,
        private readonly string $url,
        private readonly int $parts,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject("Deine Bilder aus „{$this->gallery->title}“ stehen bereit")
            ->greeting('Hallo,')
            ->line($this->parts === 1
                ? 'Eure Bilder stehen zum Download bereit.'
                : "Eure Bilder stehen in {$this->parts} Teilen zum Download bereit.")
            ->action('Herunterladen', $this->url)
            ->line('Der Link ist '.GalleryDownloadLink::VALID_FOR_DAYS.' Tage gültig.');

        return $this->appendStudioMailIdentity($message);
    }
}
