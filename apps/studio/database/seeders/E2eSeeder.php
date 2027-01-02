<?php

namespace Database\Seeders;

use App\Automation\Actions\SeedWorkflowTemplates;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Support\WorkflowTemplates;
use App\Catalog\Models\Package;
use App\Catalog\Models\PackageItem;
use App\Crm\Enums\BookedVia;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\ProjectFieldType;
use App\Crm\Enums\ProjectType;
use App\Crm\Enums\ShootStatus;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\FormField;
use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use App\Crm\Models\FormTemplate;
use App\Crm\Models\Lead;
use App\Crm\Models\ProjectField;
use App\Crm\Models\ProjectType as ProjectTypeModel;
use App\Crm\Models\Shoot;
use App\Engagement\Actions\PostMessage;
use App\Engagement\Actions\StartThread;
use App\Enums\StaffRole;
use App\Gallery\Actions\EnsureGalleryCover;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Media\Enums\AssetStatus;
use App\Media\Models\Asset;
use App\Models\StaffInvitation;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Portal\Models\ClientAccess;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Accounts used only by the Playwright suite. Never registered in
 * DatabaseSeeder — it is invoked explicitly by the e2e setup.
 */
class E2eSeeder extends Seeder
{
    private const IMAGE_WIDTH = 1200;

    private const IMAGE_HEIGHT = 800;

    /** The invitation link's token, spelled the same way in visual.spec.ts. */
    public const INVITATION_TOKEN = 'e2e-einladung';

    /** The client's magic link, spelled the same way in gallery-selection.spec.ts. */
    public const ACCESS_TOKEN = 'e2e-zugang';

    /** For back-button.spec.ts, one per test: a magic link is spent once. */
    public const BACK_ACCESS_TOKENS = ['e2e-zugang-zurueck', 'e2e-zugang-geladen', 'e2e-zugang-tabs'];

    public function run(): void
    {
        // db:seed --class=E2eSeeder is directly invocable and bypasses
        // DatabaseSeeder's own guard — same reasoning as DatabaseSeeder,
        // duplicated here because this seeder is never called from there.
        if (app()->isProduction()) {
            return;
        }

        // The Playwright accounts below sign in past this seeder's own
        // wizard on purpose — E2eSeeder is idempotent fixture data, not a
        // first-run scenario, and no spec here exercises /einrichtung/studio.
        // The cache flush matters here too: StudioSettings::current() reads
        // through a redis-backed cache this raw update does not bust (see
        // its own doc comment), and this seeder can run against a
        // dev-server process that already has the pre-onboarding row cached.
        // T-08's four client switches default to off, and a screen behind an
        // off switch answers 404 — so the mailbox and the payment screen have
        // no frame in any database that has not turned them on.
        StudioSettings::query()->update([
            'onboarding_completed_at' => now(),
            // The closure is the one switch a spec turns on and off again. If
            // a run dies between the two, this seeder is the way back.
            'portal_maintenance_enabled' => false,
            'portal_messaging_mode' => 'any',
            'portal_accept_quotes_enabled' => true,
            'portal_payment_status_enabled' => true,
        ]);
        Cache::store('redis')->flush();

        User::updateOrCreate(
            ['email' => 'e2e-basic@studio.test'],
            [
                'name' => 'E2E Basic',
                'password' => 'correct-horse',
                'role' => StaffRole::Admin,
            ],
        );

        User::updateOrCreate(
            ['email' => 'e2e-mfa@studio.test'],
            [
                'name' => 'E2E MFA',
                'password' => 'correct-horse',
                'role' => StaffRole::Admin,
                'mfa_secret' => 'JBSWY3DPEHPK3PXP',
                'mfa_confirmed_at' => now(),
                'mfa_recovery_codes' => [],
            ],
        );

        $this->seedOutdatedWorkflow();
        app(SeedWorkflowTemplates::class)();
        $this->seedInvitation();
        $this->seedProjectFields();
        $this->seedOccupiedDate();
        $this->seedEditableRecords();
        $this->seedBooking();
        $this->seedClientAccess();
    }

    /** Re-armed on every seed: a magic link is spent once. A preview link would not do, its session cannot write. */
    private function seedClientAccess(): void
    {
        $contact = Contact::query()->where('email', 'e2e-kundin@example.test')->firstOrFail();

        foreach ([self::ACCESS_TOKEN, ...self::BACK_ACCESS_TOKENS] as $token) {
            ClientAccess::updateOrCreate(
                ['token_hash' => ClientAccess::hash($token)],
                ['contact_id' => $contact->id, 'expires_at' => now()->addDays(ClientAccess::INVITATION_VALID_FOR_DAYS)],
            )->forceFill(['consumed_at' => null])->save();
        }

        // "Zur Liste" only stands in the selection bar once a named list exists.
        GalleryList::firstOrCreate([
            'gallery_id' => Gallery::query()->where('title', 'E2E Galerie')->firstOrFail()->id,
            'contact_id' => $contact->id,
            'name' => 'E2E Liste',
        ]);
    }

    /**
     * A live invitation with a token the spec can spell. The screen behind it
     * is a 404 for anything else, and the real token only ever exists in an
     * inbox.
     */
    private function seedInvitation(): void
    {
        StaffInvitation::updateOrCreate(
            ['email' => 'e2e-eingeladen@studio.test'],
            [
                'name' => 'E2E Eingeladen',
                'role' => StaffRole::Manager,
                'token_hash' => StaffInvitation::hash(self::INVITATION_TOKEN),
                'expires_at' => now()->addDays(StaffInvitation::VALID_FOR_DAYS),
                'accepted_at' => null,
                'invited_by_id' => User::query()->firstOrFail()->id,
            ],
        );
    }

    /**
     * C-25: what a Hochzeit carries beyond its name. One field of each shape
     * that renders differently — a number with a unit, a closed list, a
     * growing tag list, a switch — so the panel and the project's "Details"
     * both have something to draw.
     */
    private function seedProjectFields(): void
    {
        $wedding = ProjectTypeModel::query()->where('key', ProjectType::Wedding->value)->first();

        if ($wedding === null) {
            return;
        }

        $fields = [
            ['gaeste', 'Gäste', ProjectFieldType::Number, null, 'Personen', false],
            ['location_art', 'Location-Art', ProjectFieldType::Select, ['Scheune', 'Schloss', 'Hotel', 'Standesamt', 'Draußen'], null, true],
            ['trauung', 'Trauung', ProjectFieldType::Select, ['Frei', 'Kirchlich', 'Standesamt'], null, false],
            ['stil', 'Stil', ProjectFieldType::Tags, ['Boho', 'Vintage', 'Klassisch', 'Modern'], null, true],
            ['zweiter_fotograf', 'Zweiter Fotograf', ProjectFieldType::Boolean, null, null, false],
        ];

        foreach ($fields as $order => [$key, $label, $type, $options, $unit, $open]) {
            ProjectField::updateOrCreate(
                ['project_type_id' => $wedding->id, 'key' => $key],
                [
                    'label' => $label,
                    'type' => $type,
                    'options' => $options,
                    'unit' => $unit,
                    'allow_new_options' => $open,
                    'sort_order' => $order,
                ],
            );
        }
    }

    /**
     * One booked Saturday, so the capture journey has a real collision to warn
     * about. Owned by this seeder rather than borrowed from DemoCrmSeeder: an
     * e2e fixture that depends on demo data breaks the moment the demo cast is
     * edited for a screenshot.
     *
     * updateOrCreate on the project keeps the seeder idempotent — Playwright
     * runs it before every local suite against a database that is not reset.
     */
    private function seedOccupiedDate(): void
    {
        $project = ClientCase::updateOrCreate(
            ['name' => 'Meier & Kowalski — Hochzeit'],
            // Visible in the portal, and with nothing reserved on it: that is
            // the state CaseController renders Projects/Inquiry for, and
            // there is otherwise no database in which that screen has a frame.
            ['type' => ProjectType::Wedding, 'portal_visible' => true],
        );

        if ($project->wasRecentlyCreated) {
            $project->attachContact(
                Contact::create(['name' => 'Meier & Kowalski']),
                CaseContactRole::Primary,
            );

            Lead::factory()->for($project, 'case')->create([
                'captured_by_id' => User::query()->firstOrFail()->id,
            ]);

            Shoot::create([
                'case_id' => $project->id,
                'kind' => 'Hochzeitstag',
                'date' => '2026-06-14',
                'venue_name' => 'Gut Basthorst',
                'venue_city' => 'Basthorst',
                'is_primary' => true,
            ]);

        }
    }

    /**
     * One of each record whose editor only exists once the record does: a
     * package, a questionnaire template with an instance on a project, and a
     * quote still in draft. Without them the screens render their empty state
     * and a pixel baseline of that empty state proves nothing about the
     * editor behind it — see
     * docs/superpowers/specs/2026-08-19-tailwind-only-migration-design.md.
     *
     * Named "E2E …" so a developer looking at their own database can tell at
     * a glance where the row came from.
     */
    /** Zahlungen as a copy of an older standard, so the editor and the list offer the newer one. */
    private function seedOutdatedWorkflow(): void
    {
        $templates = app(WorkflowTemplates::class);
        $template = $templates->find('zahlungen');
        $graph = $templates->graph($template);
        $mail = collect($graph['nodes'])->search(fn ($node) => data_get($node, 'params.channel') === 'mail');
        $graph['nodes'][$mail]['params']['body'] .= ' Alt.';

        $workflow = WorkflowDefinition::query()->firstOrCreate(['key' => 'zahlungen'], ['name' => $template['name'], 'mode' => WorkflowMode::Off, 'source_template_key' => 'zahlungen']);
        $workflow->update(['source_template_version' => 0]);
        $workflow->versions()->where('status', WorkflowVersionStatus::Draft)->delete();
        $workflow->published()->firstOrNew([], ['version' => (int) $workflow->versions()->max('version') + 1, 'status' => WorkflowVersionStatus::Published, 'validated_at' => now(), 'published_at' => now()])
            ->fill(['graph' => $graph, 'source_template_version' => 0])
            ->save();
    }

    private function seedEditableRecords(): void
    {
        $package = Package::firstOrCreate(['name' => 'E2E Paket']);

        if ($package->wasRecentlyCreated) {
            PackageItem::factory()->for($package)->create();
        }

        $template = FormTemplate::firstOrCreate(
            ['name' => 'E2E Fragebogen'],
            ['project_type' => ProjectType::Wedding],
        );

        if ($template->wasRecentlyCreated) {
            FormField::factory()->for($template)->create();
        }

        $project = ClientCase::query()->where('name', 'Meier & Kowalski — Hochzeit')->first();

        if ($project === null) {
            return;
        }

        $instance = FormInstance::firstOrCreate([
            'case_id' => $project->id,
            'name' => 'E2E Fragebogen',
        ]);

        // Guarded against mass assignment on purpose — sharing a questionnaire
        // is a decision, not a form field. Set directly, and only once.
        if ($instance->shared_at === null) {
            $instance->shared_at = now();
            $instance->save();
        }

        if ($instance->wasRecentlyCreated) {
            FormInstanceField::factory()->for($instance)->create(['help' => 'Eltern, Geschwister und Großeltern genügen.']);
        }

        $quote = Quote::firstOrCreate(
            ['case_id' => $project->id, 'status' => QuoteStatus::Draft],
        );

        if ($quote->wasRecentlyCreated) {
            QuoteItem::factory()->for($quote)->create();
        }

    }

    /**
     * The booking the portal's document screens hang off: a quote that was
     * sent and a payment plan with something still open on it. Neither
     * screen renders without its record,
     * and the inquiry above deliberately has none — that is what makes it an
     * inquiry.
     */
    private function seedBooking(): void
    {
        $project = ClientCase::firstOrCreate(
            ['name' => 'E2E Buchung'],
            ['type' => ProjectType::Wedding, 'portal_visible' => true],
        );

        // C-25's "Details", answered. On this project for the same reason the
        // draft quote below is: /projekte lists booked projects only, and that
        // list is how the visual suite reaches the screen.
        $project->forceFill(['field_values' => [
            'gaeste' => 120,
            'location_art' => 'Scheune',
            'trauung' => 'Frei',
            'stil' => ['Boho', 'Vintage'],
            'zweiter_fotograf' => true,
        ]])->save();

        // The quote editor's fixture. It sits on this project rather than on
        // the inquiry above because /projekte lists booked projects only, and
        // that list is how the visual suite reaches the editor.
        $draft = Quote::firstOrCreate(['case_id' => $project->id, 'status' => QuoteStatus::Draft]);

        if ($draft->wasRecentlyCreated) {
            QuoteItem::factory()->for($draft)->create();
        }

        // The gallery and the conversation guard themselves and are seeded
        // whether or not the project is new — they were added after the
        // records below, and a developer's database already holds the rest.
        if (! $project->wasRecentlyCreated) {
            $this->seedGallery($project);
            $this->seedThread($project);

            return;
        }

        $contact = Contact::create(['name' => 'E2E Kundin', 'email' => 'e2e-kundin@example.test']);
        $project->attachContact($contact, CaseContactRole::Primary);

        // A second project, or the portal's start page redirects to the only one.
        ClientCase::create(['name' => 'E2E Portrait', 'type' => ProjectType::Portrait, 'portal_visible' => true])
            ->attachContact($contact, CaseContactRole::Primary);

        Shoot::create([
            'case_id' => $project->id,
            'kind' => 'Hochzeitstag',
            'date' => '2026-09-05',
            'venue_name' => 'Hof Eggers',
            'venue_city' => 'Winsen',
            'is_primary' => true,
            'status' => ShootStatus::Booked,
        ]);

        $quote = Quote::factory()->for($project, 'case')->create([
            'status' => QuoteStatus::Sent,
            'sent_at' => now(),
            'net' => 440000,
            'total' => 440000,
        ]);
        QuoteItem::factory()->for($quote)->create();

        $project->forceFill(['booked_at' => now(), 'booked_by_id' => User::query()->firstOrFail()->id, 'booked_via' => BookedVia::Manual])->save();

        // In one transaction: the sum-matches-total trigger is deferred to
        // commit, and a plan created outside one is checked while it still
        // has no installments under it.
        DB::transaction(function () use ($project) {
            $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => 200000]);

            PaymentInstallment::factory()->for($plan, 'plan')->count(2)->sequence(
                ['sort_order' => 0, 'due_on' => now()->subWeek()->toDateString()],
                ['sort_order' => 1, 'due_on' => now()->addMonths(2)->toDateString()],
            )->create();
        });

        $this->seedGallery($project);
        $this->seedThread($project);
    }

    /**
     * A delivered gallery with bytes behind it. Rows alone are not enough:
     * GalleryImageController encodes every variant from the original on the
     * media disk and answers 404 without one, so a seeded gallery with no
     * objects is six broken tiles.
     */
    private function seedGallery(ClientCase $project): void
    {
        $gallery = Gallery::firstOrCreate([
            'case_id' => $project->id,
            'title' => 'E2E Galerie',
        ]);

        if (! $gallery->wasRecentlyCreated) {
            return;
        }

        $disk = Storage::disk('media');
        $set = $gallery->sets()->first();

        foreach (range(1, 6) as $index) {
            $key = "galleries/e2e/{$gallery->public_id}/{$index}.jpg";
            $bytes = self::flatJpeg($index);
            // The disk is configured throw=false: a dead endpoint would
            // otherwise seed rows with no bytes and surface as hung thumbnails.
            throw_unless($disk->put($key, $bytes), RuntimeException::class, "Seeding {$key} to the media disk failed");

            Asset::create([
                'gallery_id' => $gallery->id,
                'gallery_set_id' => $set->id,
                'status' => AssetStatus::Ready,
                'key' => $key,
                'filename' => basename($key),
                'byte_size' => strlen($bytes),
                'width' => self::IMAGE_WIDTH,
                'height' => self::IMAGE_HEIGHT,
            ]);
        }

        // Der Seeder schreibt Assets direkt, geht also am Ingest vorbei —
        // ohne das stünde die eine Galerie der Suite als einzige ohne
        // Titelbild da, was es sonst nirgends mehr gibt.
        app(EnsureGalleryCover::class)($gallery->refresh());

        $gallery->publish();
    }

    /**
     * One flat colour per index. A photograph would be prettier and a pixel
     * baseline would then depend on a JPEG encoder's own version.
     */
    private static function flatJpeg(int $index): string
    {
        $image = imagecreatetruecolor(self::IMAGE_WIDTH, self::IMAGE_HEIGHT);
        imagefilledrectangle(
            $image,
            0,
            0,
            self::IMAGE_WIDTH,
            self::IMAGE_HEIGHT,
            imagecolorallocate($image, 30 + $index * 25, 60 + $index * 10, 90),
        );

        ob_start();
        imagejpeg($image, null, 82);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    /**
     * One conversation with a reply on it. The mailbox renders its empty
     * state without one, and an empty state is not the screen — the thread
     * list, the conversation and both sides of a message only exist here.
     */
    private function seedThread(ClientCase $project): void
    {
        $contact = $project->contacts()->first();

        if ($contact === null || $contact->threads()->where('subject', 'E2E Unterhaltung')->exists()) {
            return;
        }

        $thread = app(StartThread::class)($project, $contact, 'E2E Unterhaltung', 'Passt der Termin so?');

        app(PostMessage::class)($thread, User::query()->firstOrFail(), 'Ja, der Termin steht.');
    }
}
