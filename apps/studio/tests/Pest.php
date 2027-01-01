<?php

use App\Automation\Enums\AutomationAction;
use App\Automation\Enums\AutomationRecipient;
use App\Automation\Models\AutomationRule;
use App\Contracts\Enums\ContractStatus;
use App\Contracts\Models\Contract;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadStage;
use App\Crm\Enums\ShootStatus;
use App\Crm\Enums\StagePipeline;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Stage;
use App\Crm\Support\CrmVocabulary;
use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Models\DocumentTemplate;
use App\Engagement\Models\Thread;
use App\Enums\StaffRole;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryGuest;
use App\Gallery\Support\GalleryGuestPass;
use App\Media\Enums\MultipartUploadStatus;
use App\Media\Models\MultipartUpload;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\UpdatePaymentPlan;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Support\ServiceDate;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuotePaymentStage;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\AuditLogger;
use App\Support\Surface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AssumedServiceDate;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    // No feature test asserts a built asset — they assert the Inertia component
    // and the root view. Resolving the real manifest would make the PHP suite
    // depend on `pnpm build` having run first. The manifest stays proven by the
    // `web` job and by Playwright, which run against a real build.
    ->beforeEach(function () {
        $this->withoutVite();
        app()->bind(ServiceDate::class, AssumedServiceDate::class);

        // Every feature test exercises a studio that has already finished
        // onboarding — RequireStudioOnboarding would otherwise redirect any
        // authenticated GET in this directory to /einrichtung/studio.
        // tests/Feature/Settings/OnboardingTest.php resets this per test to
        // exercise the unfinished state on purpose.
        //
        // StudioSettings::current() reads through the `redis` store by name (see
        // its own doc comment) and only busts that cache from its own set()/
        // setLogo() — a raw query()->update() like this one does not, and
        // Redis outlives any one test process, so a value cached by an
        // earlier run would otherwise leak into this one. Flushing here is
        // the same fix StudioSettingsAdminTest's own beforeEach already
        // applies per-file; this makes it universal.
        // Dieselbe Begründung für die Widerrufsbelehrung: MarkQuoteSent lässt
        // kein Angebot hinaus, solange keine Quelle hinterlegt ist, und jeder
        // Test, der ein Angebot versendet, spielt ein Studio, das im Betrieb
        // steht. QuoteWiderrufGuardTest räumt die Spalte pro Test wieder ab
        // und prüft die Sperre selbst.
        if (Schema::hasTable('studio_settings')) {
            StudioSettings::query()->update([
                'onboarding_completed_at' => now(),
                'portal_legal_widerruf_url' => 'https://example.test/widerruf',
            ]);
            Cache::store('redis')->flush();
        }
    })
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Walks a decoded response body and returns the paths of any key that looks
 * like an identifier but holds an integer. Passing a model straight into
 * Inertia::render instead of wrapping it in a Data object is the ordinary way
 * the internal key escapes, and it should fail here rather than in review.
 *
 * Lives in Pest.php rather than in a test file: three suites use it now, and a
 * global function declared inside one test file is only visible to another if
 * Pest happens to load them in the right order.
 */
/**
 * The Inertia page props of a GET, for the suites that assert what a screen was
 * handed rather than how it renders.
 */
function props(string $path): array
{
    return test()->get($path)->assertOk()->viewData('page')['props'];
}

/**
 * Switches the running application onto another surface, for the suites that
 * exercise one the test process did not boot as.
 *
 * Routes are registered at boot, so setting the config alone is too late — the
 * admin's route table is already in place. This puts the whole seam across:
 * the route file, the default guard and the session cookie, which is what
 * makes a request behave as it would in that process.
 */
function useSurface(string $surface): void
{
    config([
        'surface.name' => $surface,
        'session.cookie' => Surface::COOKIES[$surface],
    ]);

    // Route::setRoutes() itself already keeps route()/URL:: working: it
    // updates the container's 'routes' binding, and RoutingServiceProvider
    // wires a 'routes'-rebinding listener (see its registerUrlGenerator())
    // that calls the *existing* UrlGenerator's setRoutes() the moment that
    // happens — safe, because 'url' is never forgotten here, only updated
    // in place. (An earlier version of this helper called
    // app()->forgetInstance('url') to work around what turned out to be a
    // different problem below — that forced RoutingServiceProvider's
    // extend() step to re-run and register a second, third, ... "routes"
    // rebinding listener on every surface switch, and each one calling
    // $app['url'] while 'url' was mid-(re)build recursed without end. A
    // test that crosses surfaces more than once — Portal\RevocationTest's
    // admin round-trip — hit a real stack overflow from it.)
    Route::setRoutes(new RouteCollection);
    Surface::registerRoutes();

    // Route::name() only sets the route's own action['as'] — the
    // collection's name lookup table is a separate index, normally built
    // once by the framework's own boot-time pass over $file (Illuminate\
    // Foundation\Configuration\ApplicationBuilder's routing bootstrapper)
    // after every route in it is registered. Re-running Surface::
    // registerRoutes() here happens after that pass already ran once, so
    // nothing rebuilds the index for this surface's routes without this
    // call — route()/URL:: would otherwise throw RouteNotFoundException
    // even though the route is genuinely there (Route::has() and getByName()
    // read the index; iterating the collection and calling getName() on
    // each route does not).
    Route::getRoutes()->refreshNameLookups();

    Auth::shouldUse(match ($surface) {
        Surface::PORTAL => 'portal',
        Surface::API => 'api',
        default => 'staff',
    });
}

/**
 * Registers one surface's routes in isolation and returns them. Two suites
 * need it — the audience matrix and the internal-note reach test — which is
 * exactly the case the note above says belongs here rather than in whichever
 * test file happened to declare it first.
 */
function routesForSurface(string $surface): array
{
    config(['surface.name' => $surface]);

    Route::setRoutes(new RouteCollection);
    Surface::registerRoutes();

    return collect(Route::getRoutes()->getRoutes())->all();
}

/**
 * A staff user, optionally holding a specific role. Lives here rather than in
 * whichever test file happened to declare it first — Catalog and Queue both
 * need one now, and a global function declared inside one test file collides
 * the moment a second file declares the same name.
 */
function staffMember(?StaffRole $role = null): User
{
    return User::factory()->withMfa()->create($role ? ['role' => $role] : []);
}

/**
 * Ein Studio-Nutzer und ein Projekt — der Aufbau, mit dem jede Angebots-Suite
 * beginnt. Hier statt in der Datei, die ihn zuerst erklaerte: vier tun das
 * inzwischen, und eine in einer Testdatei erklaerte Funktion sieht die
 * naechste nur, wenn Pest sie in der richtigen Reihenfolge laedt.
 *
 * @return array{0: User, 1: ClientCase}
 */
function studioWithProject(): array
{
    return [User::factory()->withMfa()->create(), ClientCase::factory()->create()];
}

/**
 * A Sanctum plain-text token for anything HasApiTokens — an ApiToken (I-01)
 * or a Contact's own guest token (G-01). Several api-surface suites need one
 * now, and a global function declared inside one test file collides the
 * moment a second file declares the same name — see useSurface()'s own note
 * just above for why this lives here rather than there.
 */
function bearerToken(mixed $tokenable): string
{
    return $tokenable->createToken('t')->plainTextToken;
}

/** A case a client mail can leave: a primary contact with an address. */
function mailableCase(): ClientCase
{
    $case = ClientCase::factory()->create();
    $case->attachContact(Contact::factory()->create(['email' => fake()->unique()->safeEmail()]), CaseContactRole::Primary);

    return $case;
}

/**
 * A booked project with a primary contact — the fixture the merge fields
 * resolve against (project.name, contact.name, project.bookedAt). Lives here
 * because a global function declared inside one test file collides the
 * moment a second file declares the same name.
 */
function bookedContactProject(): ClientCase
{
    $project = ClientCase::factory()->booked()->create(['name' => 'Hochzeit Meier & Kowalski', 'booked_at' => '2026-06-14 00:00:00']);
    $contact = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);

    return $project;
}

/** ClientCase::factory()->booked() for a project a test already holds. */
function markBooked(ClientCase $project, array $attributes = []): ClientCase
{
    $project->forceFill(Arr::only(ClientCase::factory()->booked()->raw($attributes), ['booked_at', 'booked_by_id', 'booked_via']))->save();

    return $project;
}

/**
 * A Contract already in the `rendered` state, with real bytes sitting on the
 * faked `documents` disk at its artifact_path — call Storage::fake('documents')
 * before this.
 */
function renderedContract(?ClientCase $project = null, string $bytes = '%PDF-stored-bytes'): Contract
{
    $contract = Contract::factory()
        ->for($project ?? ClientCase::factory(), 'case')
        ->for(DocumentTemplate::factory(), 'template')
        ->create(['status' => ContractStatus::Pending]);

    $path = "contracts/test/{$contract->public_id}.pdf";
    Storage::disk('documents')->put($path, $bytes);
    $contract->update(['status' => ContractStatus::Rendered, 'artifact_path' => $path, 'rendered_at' => now()]);

    return $contract->fresh();
}

/**
 * An Aws\S3\S3Client wired to Aws\MockHandler instead of a live bucket — the
 * boundary ReapIncompleteMultipartUploadsTest's own comment flags as having
 * "no fake for that boundary exists in this repo yet" at the time G-01a
 * shipped. G-02's MultipartUploadGateway is the first thing to actually call
 * the S3 SDK's multipart operations, so this is that fake: bind the return
 * value with `$this->app->instance(S3Client::class, ...)` before hitting a
 * route that resolves MultipartUploadGateway.
 */
function mockS3Client(MockHandler $handler): S3Client
{
    return new S3Client([
        'version' => 'latest',
        'region' => 'eu-central-1',
        'credentials' => ['key' => 'test', 'secret' => 'test'],
        'handler' => $handler,
        // Matches config/filesystems.php's `media` disk — see the comment
        // there. Without it, ApplyChecksumMiddleware tries to hash (and
        // therefore seek) the request body before this test's own
        // non-seekable-stream case ever gets there.
        'request_checksum_calculation' => 'when_required',
    ]);
}

/**
 * A tiny, real (GD-encoded) JPEG — G-03's own guidance is to synthesize
 * fixture images in the test rather than check in real photos. Deliberately
 * carries no EXIF: GD cannot write it, so App\Media\Support\ExifFields is
 * unit-tested against exif_read_data()'s own array shape instead of against
 * a file this suite would have to fabricate byte-for-byte.
 */
function syntheticJpeg(int $width = 300, int $height = 200): string
{
    $image = imagecreatetruecolor($width, $height);
    for ($x = 0; $x < $width; $x++) {
        for ($y = 0; $y < $height; $y++) {
            imagesetpixel($image, $x, $y, imagecolorallocate($image, $x % 256, $y % 256, ($x + $y) % 256));
        }
    }

    ob_start();
    imagejpeg($image, quality: 90);
    $bytes = ob_get_clean();
    imagedestroy($image);

    return $bytes;
}

/**
 * A MultipartUpload already Completed, with $bytes actually sitting at its
 * quarantine key on the faked `media` disk — the state G-03's
 * App\Gallery\Actions\IngestCompletedUpload expects to find one in once
 * MultipartUploadController::complete() has run. Call Storage::fake('media')
 * before this.
 */
function completedUpload(Gallery $gallery, string $bytes, string $filename = 'IMG_0001.jpg'): MultipartUpload
{
    $upload = MultipartUpload::factory()->for($gallery)->create([
        'filename' => $filename,
        'file_size' => strlen($bytes),
        'status' => MultipartUploadStatus::Completed,
        'completed_at' => now(),
    ]);

    Storage::disk('media')->put($upload->key, $bytes);

    return $upload;
}

function integerIdPaths(mixed $node, string $path = '$'): array
{
    if (! is_array($node)) {
        return [];
    }

    $found = [];

    foreach ($node as $key => $value) {
        $childPath = $path.'.'.$key;

        // Only id-shaped keys: a map keyed by public ids (e.g. "…zzeqid") must not match by accident.
        if (is_string($key) && preg_match('/(^ids?|_ids?|Ids?)$/', $key) && is_int($value)) {
            $found[] = $childPath;
        }

        $found = [...$found, ...integerIdPaths($value, $childPath)];
    }

    return $found;
}

/**
 * E-12's inbound-mail fixtures. Both InboundMailTest and
 * InboundMimeMessageTest need the same tenant secret and the same threaded
 * project, and a global function declared inside one test file collides the
 * moment a second file declares it — the reason bookedContactProject() lives here
 * too.
 */
function inboundDomain(): string
{
    return 'in.nordlicht.test';
}

function inboundThread(string $email = 'lena@example.test'): Thread
{
    $project = bookedContactProject();
    $contact = $project->contacts()->sole();
    $contact->update(['email' => $email]);

    $thread = Thread::factory()->for($project, 'case')->create();
    $thread->participants()->create(['contact_id' => $contact->id]);

    return $thread;
}

/** The tenant's inbound secret, set and readable — see InboundAddress. */
function withSecret(string $secret = 'a-tenant-secret'): string
{
    StudioSettings::query()->firstOrFail()->forceFill(['inbound_secret' => $secret])->save();
    StudioSettings::forgetCurrent();

    return $secret;
}

/**
 * Ein bestätigter Gast in dieser Galerie und sein signierter Pass.
 *
 * Herz und Kommentar verlangen ihn seit der Gast-Identität: ohne Absender
 * gibt es keine Markierung, die ein zweites Gerät wiederfindet.
 *
 * @return array{0: GalleryGuest, 1: string}
 */
function confirmedGuest(Gallery $gallery, string $email = 'gast@example.com', string $name = 'Gast Gästin'): array
{
    $guest = GalleryGuest::create([
        'gallery_id' => $gallery->id,
        'email' => $email,
        'name' => $name,
        'identifier' => GalleryGuest::identifierFor($gallery, $email),
        'confirmed_at' => now(),
    ]);

    return [$guest, app(GalleryGuestPass::class)->issue($gallery, $guest)];
}

/**
 * The first installment of a plan on a booked project — the setup
 * every invoicing suite starts from. Moved out of InvoiceTest.php once #408
 * needed it too, for the reason studioWithProject() above already gives.
 */
function invoiceablePlan(): PaymentInstallment
{
    $project = bookedContactProject();
    // Accepted quotes carry the VAT snapshot MarkQuoteSent froze; InvoiceFigures
    // reads the invoice's mode and note from there, not from the settings.
    Quote::factory()->for($project, 'case')->create([
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        ...Quote::computeVat(0),
    ]);

    $plan = app(CreatePaymentPlan::class)($project, 150_000, ['2026-09-01', '2026-10-01']);

    return $plan->installments()->orderBy('sort_order')->first();
}

/**
 * A paid, invoiced installment — the only state a Gutschrift may be written
 * against. No Bus::fake(): the render jobs dispatch only where a template of
 * their own type exists, so the tests that want one get it. Moved out of
 * CreditNoteTest.php once the export suite needed it too, for the reason
 * invoiceablePlan() above already gives.
 */
function creditableInstallment(SettledVia $via = SettledVia::Transfer, ?string $reference = null, ?string $checkoutSessionId = null): PaymentInstallment
{
    Storage::fake('media');
    Storage::fake('documents');

    $installment = invoiceablePlan();
    app(IssueInvoice::class)($installment);
    app(MarkInstallmentPaid::class)($installment->fresh(), $via, '2026-09-02', $reference, checkoutSessionId: $checkoutSessionId);

    return $installment->fresh();
}

/**
 * AURIC-326: an issued invoice behind a rate, without IssueInvoice's
 * template and number range. The rate keeps its status.
 */
function invoiced(PaymentInstallment $rate, ?CarbonInterface $issuedAt = null): PaymentInstallment
{
    $invoice = Invoice::query()->forceCreate([
        'number' => 'RE-'.fake()->unique()->numerify('######'),
        'case_id' => $rate->case()?->id,
        'issued_at' => $issuedAt ?? now(),
    ]);
    $rate->update(['invoice_id' => $invoice->id]);

    return $rate;
}

/**
 * The Stage row behind one of the seeded default stages. Tests name a stage by
 * the enum the migration seeds from; the app takes the row.
 */
function stage(LeadStage|ShootStatus|string $stage, ?StagePipeline $pipeline = null): Stage
{
    $pipeline ??= $stage instanceof ShootStatus ? StagePipeline::Project : StagePipeline::Lead;
    $key = $stage instanceof BackedEnum ? $stage->value : $stage;

    return app(CrmVocabulary::class)->byKey($pipeline, $key);
}

/**
 * A working Aws\S3\S3Client stand-in for the whole multipart-upload
 * lifecycle (CreateMultipartUpload, UploadPart, ListParts,
 * CompleteMultipartUpload, AbortMultipartUpload) that actually retains every
 * uploaded part's bytes in $captured, keyed by upload id then part number —
 * exactly the "no fake for that boundary exists yet" gap
 * ReapIncompleteMultipartUploadsTest and MultipartUploadGatewayTest already
 * flag, extended here so a test can reassemble what was "uploaded" and
 * assert it is a genuinely valid, openable ZIP — not just that the right
 * AWS calls happened.
 *
 * @param  array<string, array<int, array{body: string, etag: string}>>  $captured
 */
function zipMultipartMock(array &$captured, array &$aborted): S3Client
{
    $nextUploadId = 0;

    $respond = function ($command) use (&$captured, &$aborted, &$nextUploadId) {
        return match ($command->getName()) {
            'CreateMultipartUpload' => new Result(['UploadId' => 'upload-'.(++$nextUploadId)]),
            'UploadPart' => (function () use ($command, &$captured) {
                $uploadId = $command['UploadId'];
                $partNumber = $command['PartNumber'];
                $etag = "\"part-{$uploadId}-{$partNumber}\"";
                $captured[$uploadId][$partNumber] = ['body' => (string) $command['Body'], 'etag' => $etag];

                return new Result(['ETag' => $etag]);
            })(),
            'ListParts' => new Result([
                'Parts' => collect($captured[$command['UploadId']] ?? [])
                    ->map(fn ($part, $number) => ['PartNumber' => $number, 'Size' => strlen($part['body']), 'ETag' => $part['etag']])
                    ->values()->all(),
                'IsTruncated' => false,
            ]),
            'CompleteMultipartUpload' => new Result(['ETag' => '"final"']),
            'AbortMultipartUpload' => (function () use ($command, &$aborted) {
                $aborted[] = $command['UploadId'];

                return new Result([]);
            })(),
            default => throw new RuntimeException("Unexpected S3 call: {$command->getName()}"),
        };
    };

    return mockS3Client(new MockHandler(array_fill(0, 200, $respond)));
}

/** The bytes captured for one upload id, reassembled in part order — the exact object App\Media\Services\MultipartZipUploader would have produced on S3. */
function assembledUpload(array $captured, string $uploadId): string
{
    ksort($captured[$uploadId]);

    return implode('', array_map(fn ($part) => $part['body'], $captured[$uploadId]));
}

/** A mail template, made the studio's standard for $occasion. */
function mailDefault(string $occasion, ?string $subject, string $body): void
{
    $template = DocumentTemplate::createFirstVersion([
        'type' => DocumentTemplateType::Mail->value,
        'name' => $occasion,
        'subject' => $subject,
        'body' => '<p>'.$body.'</p>',
    ]);

    app(UpdateStudioSetting::class)('mail_defaults', [$occasion => $template->family_id], null);
}

/** Bytes in a real temp file: a fake UploadedFile reports its type from the name, a real one from the content. */
function legacyUpload(string $bytes, string $name): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'legacy');
    file_put_contents($path, $bytes);

    return new UploadedFile($path, $name, null, null, true);
}

/** $salt makes two PDFs differ. */
function legacyPdf(string $name = 'rechnung.pdf', string $salt = 'a'): UploadedFile
{
    return legacyUpload("%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\n% {$salt}\ntrailer<</Root 1 0 R>>\n%%EOF\n", $name);
}

function legacyPng(string $name = 'scan.png'): UploadedFile
{
    return legacyUpload(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='), $name);
}

/** The default rules as a legacy studio ran them once every client text had been previewed. */
function seedLiveAutomationRules(): void
{
    foreach (config('automation.rules') as $entry) {
        $entry = array_map(fn ($value) => is_array($value) ? $value[StudioSettings::current()->client_register] : $value, $entry);
        $client = ($entry['recipient_type'] ?? AutomationRecipient::Client) === AutomationRecipient::Client;

        AutomationRule::create([...$entry, 'action' => $client ? AutomationAction::MailDraft : $entry['action'] ?? AutomationAction::Notice, 'is_active' => true]);
    }

    AutomationRule::query()->update(['previewed_at' => now()]);
}

/** The file DeleteGallery leaves and the audit row that is the only trace of it, as before or after AURIC-337 by the shape of $favorites. */
function deletedGalleryExport(string $gallery, ?int $caseId, array $favorites, array $comments = [], string $title = 'Alt'): string
{
    AuditLogger::record('gallery.deleted', subject: $gallery, projectId: $caseId);
    Storage::disk('documents')->put($path = "exports/galleries/{$gallery}.json", json_encode(['gallery' => $gallery, 'title' => $title, 'favorites' => $favorites, 'comments' => $comments]));

    return $path;
}

/** @return list<string> a cached variant of $key without and one with watermark, as ImageVariant::deliver() lays them out */
function cachedVariants(string $key): array
{
    $paths = ["variants/800/webp/{$key}.webp", "variants/400/jpeg/0123456789abcdef/{$key}.jpeg"];
    foreach ($paths as $path) {
        Storage::disk('media')->put($path, 'v');
    }

    return $paths;
}

/**
 * AURIC-444: an accepted quote sent at its own VAT rate, one position per net amount.
 *
 * @param  int|list<int>  $net
 */
function auric444cQuote(ClientCase $project, int|array $net, int $rate = 1900, string $title = 'Position', array $attributes = [], array $stages = []): Quote
{
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', $rate, null);

    $quote = Quote::factory()->create([
        'case_id' => $project->id,
        'status' => QuoteStatus::Draft,
        'number' => 'AN-'.(Quote::query()->count() + 1),
        ...$attributes,
    ]);
    foreach (array_values((array) $net) as $index => $price) {
        $quote->items()->create(['title' => trim($title.' '.($index ?: '')), 'quantity' => 1, 'unit_price' => $price, 'sort_order' => $index]);
    }

    foreach ($stages as $index => $percent) {
        QuotePaymentStage::factory()->for($quote)->create(['percent' => $percent, 'minimum' => 0, 'sort_order' => $index]);
    }

    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    return $quote->fresh();
}

/**
 * A plan over an accepted quote whose lines are the given gross amounts.
 *
 * @param  array<string, int>  $gross  category => gross cents
 * @param  list<int>  $amounts
 */
function taxedPlan(array $gross, array $amounts): array
{
    $project = bookedContactProject();
    $quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft]);

    foreach ($gross as $category => $cents) {
        // Under § 19 the typed price is already the price.
        $rate = StudioSettings::current()->vat_mode === 'small_business' ? 0 : ($category === 'reduced' ? 700 : 1900);
        $quote->items()->create([
            'title' => $category, 'quantity' => 1, 'tax_category' => $category,
            'unit_price' => intdiv($cents * 10_000 + intdiv(10_000 + $rate, 2), 10_000 + $rate),
        ]);
    }

    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();
    expect($quote->fresh()->gross())->toBe(array_sum($gross));

    $total = array_sum($gross);
    $plan = app(CreatePaymentPlan::class)($project, $total, array_slice(['2026-09-01', '2026-10-01', '2026-11-01'], 0, count($amounts)));
    $plan = app(UpdatePaymentPlan::class)($plan->fresh(), $total, $plan->installments()->get()->values()->map(fn ($row, int $index) => [
        'public_id' => $row->public_id, 'amount' => $amounts[$index], 'due_on' => $row->due_on->toDateString(),
    ])->all());

    return $plan->installments()->orderBy('sort_order')->get()->all();
}

/** bookedContactProject() for tests that need more than one. */
function anotherBookedProject(): ClientCase
{
    $project = ClientCase::factory()->booked()->create();
    $project->attachContact(Contact::factory()->create(), CaseContactRole::Primary);

    return $project;
}
