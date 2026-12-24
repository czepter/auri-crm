<?php

namespace Database\Seeders;

use App\Crm\Actions\AdvanceLeadStage;
use App\Crm\Actions\AdvanceShootStatus;
use App\Crm\Actions\CaptureInquiry;
use App\Crm\Actions\CompleteTask;
use App\Crm\Actions\CreateTask;
use App\Crm\Data\CaptureInquiryData;
use App\Crm\Enums\CaptureChannel;
use App\Crm\Enums\LeadOutcome;
use App\Crm\Enums\LeadSource;
use App\Crm\Enums\StageAnchor;
use App\Crm\Enums\StagePipeline;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\CrewAssignment;
use App\Crm\Support\CrmVocabulary;
use App\Engagement\Actions\RecordMessage;
use App\Engagement\Models\Thread;
use App\Enums\StaffRole;
use App\Gallery\Actions\CreateGallery;
use App\Gallery\Actions\EnsureGalleryCover;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GallerySet;
use App\Gallery\Support\GallerySettings;
use App\Media\Enums\AssetStatus;
use App\Media\Models\Asset;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\DetectOverdueInstallments;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceDraft;
use App\Payments\Models\PaymentInstallment;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Actions\CreateQuote;
use App\Quotes\Actions\ExpireQuotes;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Models\Quote;
use Carbon\Carbon;
use Closure;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The dataset preview deployments load through a one-shot container: the
 * DemoCrmSeeder and DemoFillSeeder cast plus every state those two leave out.
 * Runs in the production image, so no factories and no Faker.
 */
class DemoContentSeeder extends Seeder
{
    private const OWNER = 'christian@nordlicht.test';

    /** Days after the shoot at which each project stage was entered. */
    private const SHOOT_STEPS = ['shot' => 0, 'culling' => 2, 'editing' => 5, 'ready' => 14, 'delivered' => 21, 'archived' => 35];

    private const WEDDING_ITEMS = [['Hochzeitsreportage Ganztag', 'bis 10 Std. am Hochzeitstag, Bearbeitung, Online-Galerie', 350000]];

    private const WEDDING_STAGES = [[30, 'Anzahlung'], [70, 'Restzahlung']];

    private User $owner;

    public function run(): void
    {
        // Exits 0 so the preview stack starts without demo data.
        if (! config('app.demo_seed')) {
            $this->command?->info('DEMO_SEED ist nicht gesetzt, nichts zu tun.');

            return;
        }

        // Not a case or any other row staff can rename or delete: any user means
        // the database is in use, demo or not.
        if (User::query()->exists()) {
            $this->command?->info('Datenbank ist nicht leer, nichts zu tun.');

            return;
        }

        // current() caches the row inside the transaction; a rollback must not
        // leave that copy behind.
        try {
            DB::transaction(fn () => $this->seed());
        } finally {
            StudioSettings::forgetCurrent();
        }
    }

    private function seed(): void
    {
        $this->owner = User::updateOrCreate(
            ['email' => self::OWNER],
            ['name' => 'Christian Bergmann', 'password' => 'password', 'role' => StaffRole::Admin],
        );
        $this->owner->forceFill(['email_verified_at' => now()])->save();

        $this->call(DemoCrmSeeder::class);
        $this->call(DemoFillSeeder::class);

        $this->seedClosedLeads();
        // Oldest invoice first, so numbers run in date order.
        $this->seedArchivedWedding();
        $this->seedDeliveredWedding();
        $this->seedReadyWedding();
        $this->seedPortraitInEditing();
        $this->seedCorporateShoot();
        $this->seedMeierGallery();

        app(ExpireQuotes::class)();

        $this->command?->info('Demo-Login: '.self::OWNER);
    }

    private function seedClosedLeads(): void
    {
        $lost = $this->capture('Familie Wulf', null, 'portrait', 200, 50, LeadSource::Website, 'Wir suchen Familienbilder, das Budget ist knapp.');
        app(AdvanceLeadStage::class)->markLost($lost->lead()->firstOrFail(), 'Kein Budget', $this->owner, LeadOutcome::Lost, now()->subDays(44));

        $declined = $this->capture('Tim Vogel', null, 'portrait', 45, 35, LeadSource::Instagram, 'Portraits für meine Bewerbung, am liebsten an einem Samstag.');
        $this->sendQuote($declined, [['Portraitshooting', '1 Std., Studio oder Außenlocation', 29000]], 30, 60);
        app(AdvanceLeadStage::class)->markLost($declined->lead()->firstOrFail(), 'Termin bereits vergeben', $this->owner, LeadOutcome::Declined, now()->subDays(26));

        $expired = $this->capture('Jule Hartwig', null, 'portrait', 80, 34, LeadSource::Referral, 'Wir möchten ein Paarshooting zum Jahrestag.');
        $this->sendQuote($expired, [['Portraitshooting', '1 Std., Studio oder Außenlocation', 29000]], 30, 14);
    }

    private function seedDeliveredWedding(): void
    {
        $case = $this->capture('Merle Jansen', 'Ole Brandes', 'wedding', -90, 160, LeadSource::Referral, 'Wir heiraten auf einem Landgut und möchten den ganzen Tag begleitet haben.', 'Landgut Stuckenborstel', 'Sittensen');
        $quote = $this->sendQuote($case, self::WEDDING_ITEMS, 150, 14, [-140, -95]);
        $this->book($case, $quote, 148);
        $this->advanceShoot($case, 'delivered');
        $this->closeOpenTasks($case);

        [$deposit, $final] = $this->rates($case);
        $this->pay($this->invoiceRate($deposit, 140), -135);
        $this->pay($this->invoiceRate($final, 100), -92);

        $gallery = $this->gallery($case, 'Hochzeit Merle und Ole', now()->addDays(30), ['Trauung' => 8, 'Feier' => 6, 'Details' => 4], 'open');
        $gallery->rotateViewPassword('demo');
    }

    private function seedReadyWedding(): void
    {
        $case = $this->capture('Katharina Lorenz', 'Jan Beck', 'wedding', -35, 110, LeadSource::Instagram, 'Standesamt und Feier im Garten, wir freuen uns auf euren Vorschlag.', 'Gutshaus Wulfsdorf', 'Ahrensburg');
        $quote = $this->sendQuote($case, self::WEDDING_ITEMS, 90, 14, [-80, -10]);
        $this->book($case, $quote, 88);
        $this->advanceShoot($case, 'ready');
        $this->closeOpenTasks($case);

        [$deposit, $final] = $this->rates($case);
        $this->pay($this->invoiceRate($deposit, 85), -78);
        $this->invoiceRate($final, 24);
        app(DetectOverdueInstallments::class)->markOverdue($final->fresh());

        $gallery = $this->gallery($case, 'Hochzeit Katharina und Jan', null, ['Trauung' => 5, 'Feier' => 5], publish: false);
        $gallery->assets()->create([
            'gallery_set_id' => $gallery->sets()->firstOrFail()->id,
            'status' => AssetStatus::Failed,
            'filename' => 'DSC_0011.jpg',
            'error' => 'Das Bild konnte nicht verarbeitet werden.',
        ]);

        $this->crew($case, [$this->owner, $this->nina()]);

        app(CreateTask::class)->forCase($case, ['title' => 'Galerie freigeben', 'audience' => 'internal', 'due_on' => today()->subDays(3)->toDateString()]);

        $this->conversation($case, [
            [$case->primaryContact(), 'Hallo, die Restrechnung ist noch offen. Können wir sie bis Ende des Monats begleichen?', 6],
            [$this->owner, 'Hallo, das ist in Ordnung. Die Galerie schalte ich nach Zahlungseingang frei.', 5],
            [$case->primaryContact(), 'Danke, wir überweisen Anfang nächster Woche.', 4],
            [$this->owner, 'Gut, die Bilder sind bis dahin fertig bearbeitet.', 4],
        ], 'Restzahlung');
    }

    private function seedCorporateShoot(): void
    {
        $case = $this->capture('Stefan Hofmann', null, 'other', -12, 60, LeadSource::Website, 'Wir brauchen Porträts für das Team und die neue Website.', 'Büro Hofmann', 'Hamburg', 'Firmenporträts', 'Hofmann Firmenporträts');
        $quote = $this->sendQuote($case, [['Firmenporträts', 'bis 8 Personen vor Ort', 62000]], 40, 14);
        $this->book($case, $quote, 38);
        $this->advanceShoot($case, 'shot');
        $this->crew($case, [$this->nina()]);

        $due = today()->addDays(14)->toDateString();
        $issuedOn = today()->subDay()->toDateString();
        $invoice = $this->asOf(1, fn () => app(IssueInvoice::class)->positions(
            $case->primaryContact(), $case,
            [['title' => 'Firmenporträts', 'quantity' => 1, 'unit_price' => 62000]],
            $due,
            ['issued_on' => $issuedOn],
            $this->owner,
        ));
        $invoice->update(['sent_at' => now()->subDay()]);

        $task = app(CreateTask::class)->forCase($case, ['title' => 'Rechnung vorbereiten', 'audience' => 'internal', 'due_on' => today()->subDays(2)->toDateString()]);
        app(CompleteTask::class)($task, $this->owner, today()->subDay()->toDateString());
    }

    private function seedPortraitInEditing(): void
    {
        $case = $this->capture('Clara Neumann', null, 'portrait', -20, 55, LeadSource::Instagram, 'Ich möchte Bewerbungsfotos und ein paar freie Porträts.', 'Studio');
        $quote = $this->sendQuote($case, [['Portraitshooting', '1 Std., Studio oder Außenlocation', 29000]], 45, 14);
        $this->book($case, $quote, 43);
        $this->advanceShoot($case, 'editing');

        $due = today()->addDays(4)->toDateString();
        $issuedOn = today()->subDays(10)->toDateString();
        $invoice = $this->asOf(10, fn () => app(IssueInvoice::class)->positions(
            $case->primaryContact(), $case,
            [['title' => 'Portraitshooting', 'quantity' => 1, 'unit_price' => 29000]],
            $due,
            ['issued_on' => $issuedOn],
            $this->owner,
        ));
        app(MarkInstallmentPaid::class)(
            $invoice->installments()->firstOrFail()->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'Überweisung Teilzahlung', $this->owner, 15000,
        );

        app(CreateTask::class)->forCase($case, ['title' => 'Bildauswahl treffen', 'audience' => 'client', 'due_on' => today()->addDays(5)->toDateString()]);

        InvoiceDraft::create([
            'case_id' => $case->id,
            'contact_id' => $case->primaryContact()->id,
            'created_by' => $this->owner->id,
            'payload' => [
                'case_id' => $case->public_id,
                'contact_id' => $case->primaryContact()->public_id,
                'due_on' => today()->addDays(14)->toDateString(),
                'items' => [['title' => 'Fine-Art-Abzüge', 'description' => '3 Abzüge, 30 x 45 cm', 'quantity' => 3, 'unit_price' => 4500]],
            ],
        ]);
    }

    private function seedArchivedWedding(): void
    {
        $case = $this->capture('Torben Seidel', 'Anja Pohl', 'wedding', -150, 240, LeadSource::WeddingFair, 'Wir haben euch auf der Hochzeitsmesse gesehen und möchten euch für unsere Hochzeit buchen.', 'Hofgut Lüneburg', 'Lüneburg');
        $quote = $this->sendQuote($case, self::WEDDING_ITEMS, 200, 14);
        $this->book($case, $quote, 198);
        $this->advanceShoot($case, 'archived');
        $this->closeOpenTasks($case);

        $issue = function (int $net, int $issuedDaysAgo) use ($case) {
            $due = today()->subDays($issuedDaysAgo - 14)->toDateString();
            $issuedOn = today()->subDays($issuedDaysAgo)->toDateString();

            return $this->asOf($issuedDaysAgo, fn () => app(IssueInvoice::class)->positions(
                $case->primaryContact(), $case,
                [['title' => 'Hochzeitsreportage Ganztag', 'quantity' => 1, 'unit_price' => $net]],
                $due,
                ['issued_on' => $issuedOn],
                $this->owner,
            ));
        };

        $wrong = $issue(380000, 166);
        $this->asOf(165, fn () => app(CancelInvoice::class)($wrong, CancellationKind::Correction, 'Falscher Betrag', $this->owner));

        $this->pay($issue(350000, 165), -141);

        $this->gallery($case, 'Hochzeit Torben und Anja', now()->subDays(5), ['Trauung' => 4, 'Feier' => 4]);
    }

    private function seedMeierGallery(): void
    {
        $gallery = Gallery::query()->where('title', 'Verlobungsshooting')->firstOrFail();
        $gallery->update(['design' => $gallery->design ?? GallerySettings::design()]);

        $this->seedImages($gallery, ['Porträt' => 6, 'Spaziergang' => 4, 'Detail' => 4]);

        $version = $gallery->publish();
        $keys = $gallery->assets()->orderBy('id')->pluck('key');

        foreach ([0, 2, 7] as $index) {
            AssetFavorite::create(['gallery_version_id' => $version->id, 'asset_key' => $keys[$index], 'guest_identifier' => (string) Str::uuid()]);
        }

        AssetComment::create([
            'gallery_version_id' => $version->id,
            'asset_key' => $keys[2],
            'guest_identifier' => (string) Str::uuid(),
            'body' => 'Das nehmen wir für die Einladung.',
        ]);
    }

    private function capture(
        string $name,
        ?string $partner,
        string $type,
        ?int $shootDays,
        int $capturedDaysAgo,
        LeadSource $source,
        string $text,
        ?string $venue = null,
        ?string $city = null,
        ?string $typeOther = null,
        ?string $projectName = null,
    ): ClientCase {
        return app(CaptureInquiry::class)(new CaptureInquiryData(
            contact_id: null,
            contact_name: $name,
            contact_email: Str::slug($name, '.').'@example.test',
            contact_phone: null,
            project_name: $projectName ?? trim($name.($partner ? ' & '.$partner : '')),
            type: $type,
            source: $source,
            captured_via: CaptureChannel::Email,
            date: $shootDays === null ? null : today()->addDays($shootDays)->toDateString(),
            inquiry_text: $text,
            referred_by_contact_id: null,
            type_other: $typeOther,
            people: $partner === null ? [] : [['name' => $partner, 'email' => null, 'phone' => null]],
            captured_at: now()->subDays($capturedDaysAgo)->toIso8601String(),
            venue_name: $venue,
            venue_city: $city,
        ), $this->owner);
    }

    /**
     * @param  list<array{string, string, int}>  $items  title, description, net unit price
     * @param  list<int>  $stageDays  day offsets from today of the 30/70 payment stages, none for a single invoice
     */
    private function sendQuote(ClientCase $case, array $items, int $sentDaysAgo, int $validDays, array $stageDays = []): Quote
    {
        $sent = now()->subDays($sentDaysAgo)->setTime(10, 0);
        $quote = app(CreateQuote::class)($case, $this->owner, $sent->copy()->addDays($validDays)->toDateString());

        foreach ($items as $index => [$title, $description, $price]) {
            $quote->items()->create(['title' => $title, 'description' => $description, 'quantity' => 1, 'unit_price' => $price, 'sort_order' => $index]);
        }

        $quote->recalculateTotal();

        foreach ($stageDays as $index => $offset) {
            [$percent, $label] = self::WEDDING_STAGES[$index];
            $quote->paymentStages()->create(['percent' => $percent, 'label' => $label, 'sort_order' => $index, 'due_on' => today()->addDays($offset)->toDateString()]);
        }

        return app(MarkQuoteSent::class)($quote->refresh(), 'mail', $this->owner, $sent);
    }

    /** Booking creates the payment plan from the quote's stages. */
    private function book(ClientCase $case, Quote $quote, int $acceptedDaysAgo): void
    {
        $at = now()->subDays($acceptedDaysAgo)->setTime(14, 0);

        app(AcceptQuote::class)($quote, $case->primaryContact(), null, at: $at);

        $won = app(CrmVocabulary::class)->anchored(StagePipeline::Lead, StageAnchor::Won);
        app(AdvanceLeadStage::class)($case->lead()->firstOrFail(), $won, null, $at->copy()->addHour());
    }

    private function advanceShoot(ClientCase $case, string $until): void
    {
        $shoot = $case->primaryShoot()->firstOrFail();
        $advance = app(AdvanceShootStatus::class);
        $vocabulary = app(CrmVocabulary::class);

        foreach (self::SHOOT_STEPS as $key => $daysAfter) {
            $at = $shoot->date->copy()->addDays($daysAfter)->setTime(18, 0);

            $advance($shoot->refresh(), $vocabulary->byKey(StagePipeline::Project, $key), null, $at->isFuture() ? now()->subMinute() : $at);

            if ($key === $until) {
                return;
            }
        }
    }

    private function closeOpenTasks(ClientCase $case): void
    {
        $complete = app(CompleteTask::class);

        foreach ($case->tasks()->whereNull('completed_at')->get() as $task) {
            $complete($task, $this->owner, $task->due_on?->isPast() ? $task->due_on->toDateString() : null);
        }
    }

    /** @return list<PaymentInstallment> */
    private function rates(ClientCase $case): array
    {
        return $case->paymentPlan()->firstOrFail()->installments()->orderBy('sort_order')->get()->all();
    }

    private function invoiceRate(PaymentInstallment $rate, int $issuedDaysAgo): Invoice
    {
        $case = $rate->plan->case;

        $issuedOn = today()->subDays($issuedDaysAgo)->toDateString();

        return $this->asOf($issuedDaysAgo, fn () => app(IssueInvoice::class)->positions(
            $case->primaryContact(), $case,
            [['title' => PaymentPlanData::labelForInstallment($rate), 'installment' => $rate]],
            null,
            ['issued_on' => $issuedOn],
            $this->owner,
        ));
    }

    /** Document numbers take their year from the clock, so a backdated document is issued on its day. */
    private function asOf(int $daysAgo, Closure $callback): mixed
    {
        $previous = Carbon::getTestNow();
        Carbon::setTestNow(now()->subDays($daysAgo));

        try {
            return $callback();
        } finally {
            Carbon::setTestNow($previous);
        }
    }

    private function pay(Invoice $invoice, int $paidOnOffset): void
    {
        app(MarkInstallmentPaid::class)(
            $invoice->installments()->firstOrFail()->fresh(), SettledVia::Transfer, today()->addDays($paidOnOffset)->toDateString(), 'Überweisung', $this->owner,
        );
    }

    private function nina(): User
    {
        return User::query()->where('email', 'nina@nordlicht.test')->firstOrFail();
    }

    /** @param  list<User>  $crew */
    private function crew(ClientCase $case, array $crew): void
    {
        foreach ($crew as $user) {
            CrewAssignment::create(['shoot_id' => $case->primaryShoot()->firstOrFail()->id, 'user_id' => $user->id]);
        }
    }

    /** @param  list<array{Contact|User, string, int}>  $lines  author, body, days ago */
    private function conversation(ClientCase $case, array $lines, string $subject): void
    {
        Thread::create(['case_id' => $case->id, 'subject' => $subject]);

        foreach ($lines as $index => [$author, $body, $daysAgo]) {
            app(RecordMessage::class)($case, $author, $body, now()->subDays($daysAgo)->addMinutes($index));
        }
    }

    /** @param  array<string, int>  $sets */
    private function gallery(ClientCase $case, string $title, ?\DateTimeInterface $expiresAt, array $sets, ?string $downloadRule = null, bool $publish = true): Gallery
    {
        $gallery = app(CreateGallery::class)(
            [
                'title' => $title,
                'is_external' => false,
                'expires_at' => $expiresAt,
                ...$downloadRule === null ? [] : ['download_rule' => $downloadRule],
            ],
            $case,
            $case->primaryShoot()->firstOrFail()->public_id,
            $this->owner,
        );

        $this->seedImages($gallery, $sets);

        if ($publish) {
            $gallery->publish();
        }

        return $gallery;
    }

    /**
     * Sets are created or renamed in order, each filled with generated images.
     * The tiles are encoded on the fly from the original on the media disk, so a
     * row without an object is a broken tile.
     *
     * @param  array<string, int>  $sets  set name => image count
     */
    private function seedImages(Gallery $gallery, array $sets): void
    {
        $disk = Storage::disk('media');
        $existing = $gallery->sets()->get();
        $taken = now()->subDays(30);
        $number = 0;

        foreach (array_keys($sets) as $position => $name) {
            $set = $existing[$position] ?? new GallerySet(['gallery_id' => $gallery->id]);
            $set->fill(['name' => $name, 'position' => $position, 'access' => GallerySet::GUESTS])->save();

            for ($i = 0; $i < $sets[$name]; $i++) {
                $number++;
                $portrait = $number % 4 === 0;
                [$width, $height] = $portrait ? [800, 1200] : [1200, 800];
                $key = "galleries/{$gallery->tenant_id}/{$gallery->public_id}/demo/{$number}.jpg";
                $bytes = $this->demoJpeg($number, $width, $height);

                // The disk is configured throw=false: a dead endpoint would
                // otherwise seed rows with no bytes.
                throw_unless($disk->put($key, $bytes), RuntimeException::class, "Seeding {$key} to the media disk failed");

                Asset::create([
                    'gallery_id' => $gallery->id,
                    'gallery_set_id' => $set->id,
                    'status' => AssetStatus::Ready,
                    'key' => $key,
                    'filename' => sprintf('DSC_%04d.jpg', $number),
                    'byte_size' => strlen($bytes),
                    'width' => $width,
                    'height' => $height,
                    'taken_at' => $taken->copy()->addMinutes($number),
                ]);
            }
        }

        app(EnsureGalleryCover::class)($gallery->refresh());
    }

    private function demoJpeg(int $index, int $width, int $height): string
    {
        $hue = ($index * 47) % 360;
        $image = imagecreatetruecolor($width, $height);

        for ($y = 0; $y < $height; $y++) {
            $progress = $y / $height;
            imageline($image, 0, $y, $width, $y, $this->hsl($image, $hue + $progress * 40, 0.45, 0.66 - $progress * 0.3));
        }

        imagefilledellipse($image, (int) ($width * 0.62), (int) ($height * 0.38), (int) ($width * 0.3), (int) ($width * 0.3), $this->hsl($image, $hue + 180, 0.35, 0.82));
        imagefilledrectangle($image, 0, (int) ($height * 0.78), $width, $height, $this->hsl($image, $hue + 20, 0.4, 0.22));

        ob_start();
        imagejpeg($image, null, 80);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    private function hsl(\GdImage $image, float $hue, float $saturation, float $lightness): int
    {
        $hue = fmod($hue, 360);
        $c = (1 - abs(2 * $lightness - 1)) * $saturation;
        $x = $c * (1 - abs(fmod($hue / 60, 2) - 1));
        $m = $lightness - $c / 2;

        [$r, $g, $b] = match ((int) floor($hue / 60)) {
            0 => [$c, $x, 0],
            1 => [$x, $c, 0],
            2 => [0, $c, $x],
            3 => [0, $x, $c],
            4 => [$x, 0, $c],
            default => [$c, 0, $x],
        };

        return imagecolorallocate($image, (int) round(($r + $m) * 255), (int) round(($g + $m) * 255), (int) round(($b + $m) * 255));
    }
}
