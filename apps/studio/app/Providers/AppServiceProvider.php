<?php

namespace App\Providers;

use App\Automation\Actions\DeliverWorkflowEvent;
use App\Automation\Actions\MoveWaitingRunsToZone;
use App\Automation\Actions\NotifyDraftWaiting;
use App\Automation\Actions\RescheduleWaitingRuns;
use App\Automation\Actions\Workflow\ManualSendAction;
use App\Automation\Actions\Workflow\MessageAction;
use App\Automation\Actions\Workflow\NoteAction;
use App\Automation\Actions\Workflow\NotifyTeamAction;
use App\Automation\Actions\Workflow\ReleaseQuestionnaireAction;
use App\Automation\Actions\Workflow\SetStatusAction;
use App\Automation\Actions\Workflow\TaskAction;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Jobs\DispatchWorkflowEvents;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Support\WorkflowActions;
use App\Catalog\Models\Package;
use App\Contracts\Events\ContractSigned;
use App\Contracts\Listeners\BookOnContractSigned;
use App\Crm\Actions\RescheduleAnchoredTasks;
use App\Crm\Events\CaseBooked;
use App\Crm\Events\LeadCaptured;
use App\Crm\Events\LeadStageChanged;
use App\Crm\Events\ShootStatusChanged;
use App\Crm\Listeners\ApplyTemplatesOnBooking;
use App\Crm\Listeners\ApplyTemplatesOnStage;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\FormTemplate;
use App\Crm\Models\InternalNote;
use App\Crm\Models\Lead;
use App\Crm\Models\ProjectType;
use App\Crm\Models\Shoot;
use App\Crm\Models\Stage;
use App\Crm\Models\Task;
use App\Crm\Models\TaskTemplate;
use App\Crm\Models\Voucher;
use App\Crm\Support\CaseMergeData;
use App\Crm\Support\CrmVocabulary;
use App\Documents\Contracts\MergeDataProvider;
use App\Documents\Models\DocumentTemplate;
use App\Documents\Support\FallbackAdapter;
use App\Enums\WorkflowEventType;
use App\Gallery\Models\Gallery;
use App\Gallery\Support\GalleryMergeData;
use App\Integration\Actions\ImproveDraft;
use App\Models\StudioSettings;
use App\Models\WorkflowEvent;
use App\Notifications\NotificationService;
use App\Notifications\Support\NotificationPreferences;
use App\Notifications\Support\StudioMailFooter;
use App\Notifications\Transports\InAppTransport;
use App\Notifications\Transports\MailTransport;
use App\Notifications\Transports\TelegramTransport;
use App\Payments\Events\InstallmentOverdue;
use App\Payments\Events\InstallmentPaid;
use App\Payments\Listeners\CreatePaymentPlanOnBooking;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Support\InvoiceMergeData;
use App\Policies\ClientCasePolicy;
use App\Policies\ContactPolicy;
use App\Policies\DocumentTemplatePolicy;
use App\Policies\FormTemplatePolicy;
use App\Policies\GalleryPolicy;
use App\Policies\InternalNotePolicy;
use App\Policies\LeadPolicy;
use App\Policies\PackagePolicy;
use App\Policies\ProjectTypePolicy;
use App\Policies\ShootPolicy;
use App\Policies\StagePolicy;
use App\Policies\TaskPolicy;
use App\Policies\TaskTemplatePolicy;
use App\Portal\Listeners\RevealCaseOnBooking;
use App\Quotes\Models\Quote;
use App\Quotes\Support\QuoteMergeData;
use App\Staff\Listeners\NotifyStudioOfDomainEvent;
use App\Staff\Listeners\WithholdClientMail;
use App\Support\DraftImprover;
use App\Support\PersonalAccessToken;
use App\Support\Surface;
use Aws\S3\S3Client;
use Dedoc\Scramble\Scramble;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use League\Flysystem\Filesystem;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // G-01: Scramble's own docs UI and docs.json routes register
        // themselves on every surface regardless of Surface::registerRoutes()
        // — a package boots the same way in every process. Surface's own
        // rule is that a surface carries a route by putting it in that
        // surface's file, enforced by absence rather than by middleware (see
        // config/surface.php); a vendor package registering its own routes
        // behind our back is exactly the hole that rule exists to not have.
        // The committed packages/contracts/openapi.json is this app's only
        // exposure of the document — see the `scramble:export` CI step.
        Scramble::ignoreDefaultRoutes();

        // E-07: the transport registry. A new channel is added here, never
        // wired to a domain event directly — see NotificationService's own
        // docblock. NotificationPreferences is T-11's own gate, autowired
        // the same as any other constructor dependency.
        $this->app->singleton(NotificationService::class, fn ($app) => new NotificationService(
            [
                $app->make(MailTransport::class),
                $app->make(InAppTransport::class),
                $app->make(TelegramTransport::class),
            ],
            $app->make(NotificationPreferences::class),
        ));

        // G-02: the one seam App\Media\Services\MultipartUploadGateway uses
        // to reach past Flysystem, the same boundary
        // ReapIncompleteMultipartUploads already crosses (Storage::disk('media')
        // ->getClient()) — bound here rather than constructed inline so a
        // test can swap it for an S3Client wired to Aws\MockHandler instead
        // of a live bucket.
        $this->app->singleton(S3Client::class, fn () => Storage::disk('media')->getClient());

        $this->app->singleton(CrmVocabulary::class);
        $this->app->bind(DraftImprover::class, ImproveDraft::class);
        $this->app->singleton(WorkflowActions::class, function () {
            $actions = new WorkflowActions;
            $actions->register('message', MessageAction::class);
            $actions->register('task', TaskAction::class);
            $actions->register('note', NoteAction::class);
            $actions->register('set_status', SetStatusAction::class);
            $actions->register('notify_team', NotifyTeamAction::class);
            $actions->register('release_questionnaire', ReleaseQuestionnaireAction::class);
            $actions->register('manual_send', ManualSendAction::class);

            return $actions;
        });

        // #565: each module's blocks of the merge-field array, gathered by
        // DocumentMergeData. The order is the order of the blocks.
        $this->app->tag([
            CaseMergeData::class,
            InvoiceMergeData::class,
            QuoteMergeData::class,
            GalleryMergeData::class,
        ], MergeDataProvider::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->registerDocumentsDisk();

        // By address, not by `throttle:10,1`: that keys on the bearer's
        // principal, and an ApiToken is no Authenticatable.
        RateLimiter::for('legacy-document-uploads', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        RateLimiter::for('gallery-favorite', function (Request $request) {
            $scope = $request->route('gallery')?->public_id
                ?? $request->route('galleryVersion')?->public_id
                ?? (string) ($request->route('gallery') ?? $request->route('galleryVersion') ?? 'global');

            return [
                Limit::perMinute(30)->by('fav:'.$scope.':'.$request->ip()),
                Limit::perMinute(180)->by('fav-gallery:'.$scope),
            ];
        });

        RateLimiter::for('gallery-comment', function (Request $request) {
            $scope = $request->route('gallery')?->public_id
                ?? $request->route('galleryVersion')?->public_id
                ?? (string) ($request->route('gallery') ?? $request->route('galleryVersion') ?? 'global');

            return [
                Limit::perMinute(10)->by('cmt:'.$scope.':'.$request->ip()),
                Limit::perMinute(60)->by('cmt-gallery:'.$scope),
            ];
        });

        // #324: the e2e suite pins the clock for the seeder and every server,
        // or seeded dates and pixel baselines age by a day each night.
        if (config('app.e2e_now') !== null && ! $this->app->isProduction()) {
            Carbon::setTestNow(config('app.e2e_now'));
        }

        // The 'mail::' namespace (<x-mail::layout>, <x-mail::button>) only
        // exists while Illuminate\Mail\Markdown::render() is on the stack —
        // it registers it there and nowhere else, pointed at
        // config('mail.markdown.paths').'/html' (see Markdown::
        // htmlComponentPaths()). That covers every notification using the
        // default markdown template, but
        // mail.product-message/mail.blocks-message are rendered through
        // MailMessage::view(), which never touches Markdown::render() at
        // all. Registered permanently at the same path, so both routes
        // resolve the one compiled layout.
        View::addNamespace('mail', resource_path('views/vendor/mail/html'));

        // Studio-branded by default: every existing notification's mail keeps
        // working unmodified, because this only fires when nobody has already
        // passed an explicit brand. The four product mails set 'brand'
        // explicitly and this returns immediately — StaffInvited's shared
        // blocks view passes none, so it falls through to the studio default —
        // see resources/views/mail/{product,blocks}-message.blade.php.
        View::composer('mail::layout', function ($view) {
            if (($view->getData()['brand'] ?? null) !== null) {
                // The product mails' footer, here for the same reason brand is
                // resolved here: one place, rather than the same string copied
                // into four notification classes.
                $address = e(config('mail.support_address'));
                $view->with('mailFooter', $address ? "Fragen: <a href=\"mailto:{$address}\">{$address}</a>" : null);

                return;
            }

            $view->with([
                'brand' => StudioSettings::current()->display_name ?? config('app.name'),
                'showBrand' => StudioSettings::current()->mail_header_name,
                'logoUrl' => StudioSettings::current()->logo_path
                    ? rtrim((string) config('portal.url'), '/').'/branding/logo'
                    : null,
                // Signature and legal particulars belong in the footer zone,
                // not on the body as two more ->line()s. Resolved here for the
                // same reason brand is: Blade hands a view's data to no nested
                // component, so the layout's own scope is the only place that
                // can be reached.
                'mailFooter' => app(StudioMailFooter::class)(),
            ]);
        });

        // Accent is not brand-differentiated (spec §2's table has no Accent row):
        // every mail, product or studio, shows the current tenant's own accent, with
        // a neutral fallback before any studio has set one.
        View::composer('mail::button', function ($view) {
            $accent = StudioSettings::current()->profile()['accent_color'] ?? null;
            $view->with('accent', $accent ?: '#111111');
        });

        Blueprint::macro('tenantId', function () {
            /** @var Blueprint $this */
            $column = $this->uuid('tenant_id')->default(config('tenancy.tenant_id'));
            $this->index('tenant_id');

            return $column;
        });

        Blueprint::macro('publicId', function () {
            /** @var Blueprint $this */
            return $this->char('public_id', 24)->unique();
        });

        // G-01: the api surface's tokens carry this app's own tenant_id and
        // public_id — see App\Support\PersonalAccessToken's own docblock.
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // The stage table is read through one memoised instance per request
        // (CrmVocabulary) and dropped the moment a stage is written, so a
        // rename lands in the same request that saved it.
        Stage::saved(fn () => app(CrmVocabulary::class)->forget());
        Stage::deleted(fn () => app(CrmVocabulary::class)->forget());
        ProjectType::saved(fn () => app(CrmVocabulary::class)->forget());
        ProjectType::deleted(fn () => app(CrmVocabulary::class)->forget());

        // Registered by hand: auto-discovery only scans app/Listeners, and the
        // CRM keeps its listeners beside the events they answer to.
        // The settings row sits in Redis for an hour; one cached before a migration lacks its new columns.
        Event::listen(MigrationsEnded::class, fn () => StudioSettings::forgetCurrent());
        Event::listen(CaseBooked::class, ApplyTemplatesOnBooking::class);
        Event::listen(CaseBooked::class, RevealCaseOnBooking::class);
        Event::listen(CaseBooked::class, CreatePaymentPlanOnBooking::class);

        Event::listen(ContractSigned::class, BookOnContractSigned::class);

        // Every other stage of both pipelines. Booking stays above: it is
        // reachable without a lead stage ever changing.
        Event::listen(LeadStageChanged::class, [ApplyTemplatesOnStage::class, 'handleLeadStage']);
        Event::listen(ShootStatusChanged::class, [ApplyTemplatesOnStage::class, 'handleShootStatus']);

        // T-15: an anchored due date is written onto tasks.due_on, so every
        // list keeps reading one column. These three are where an anchor can
        // move — a stage entered, a status entered, a shoot date corrected.
        Event::listen(LeadStageChanged::class, fn (LeadStageChanged $event) => app(RescheduleAnchoredTasks::class)($event->lead->case));
        Event::listen(ShootStatusChanged::class, fn (ShootStatusChanged $event) => app(RescheduleAnchoredTasks::class)($event->shoot->case));
        Shoot::saved(function (Shoot $shoot) {
            if ($shoot->wasChanged('date')) {
                app(RescheduleAnchoredTasks::class)($shoot->case);

                app(RescheduleWaitingRuns::class)($shoot->case, 'shoot_date');

                $from = $shoot->getOriginal('date')?->toDateString();

                WorkflowEvent::record(
                    $from === null ? WorkflowEventType::ShootScheduled : WorkflowEventType::ShootRescheduled,
                    $shoot->case_id,
                    $from === null
                        ? ['shoot' => $shoot->public_id, 'date' => $shoot->date->toDateString()]
                        : ['shoot' => $shoot->public_id, 'from' => $from, 'to' => $shoot->date?->toDateString()],
                );
            }
        });
        StudioSettings::saved(function (StudioSettings $settings) {
            if ($settings->wasChanged('timezone')) {
                app(MoveWaitingRunsToZone::class)($settings->getOriginal('timezone') ?? config('app.timezone'), $settings->localTimezone());
            }
        });
        PaymentInstallment::saved(function (PaymentInstallment $installment) {
            if ($installment->wasChanged(['due_on', 'invoice_id']) && ($case = $installment->case()) !== null) {
                app(RescheduleWaitingRuns::class)($case, 'installment_due');
            }
        });
        Voucher::saved(function (Voucher $voucher) {
            if ($voucher->wasChanged('expires_on')) {
                app(RescheduleWaitingRuns::class)($voucher->case, 'voucher_expiry');
            }
        });
        Quote::saved(function (Quote $quote) {
            if ($quote->wasChanged(['status', 'valid_until'])) {
                app(RescheduleWaitingRuns::class)($quote->case, 'quote_valid_until');
            }
        });

        // T-11: the studio's own inbox. Four of the seven events the profile
        // screen lists have a domain event; the other three call NotifyStudio
        // from their action — see the listener's own docblock.
        Event::listen(LeadCaptured::class, [NotifyStudioOfDomainEvent::class, 'handleLeadCaptured']);
        Event::listen(ContractSigned::class, [NotifyStudioOfDomainEvent::class, 'handleContractSigned']);
        Event::listen(InstallmentPaid::class, [NotifyStudioOfDomainEvent::class, 'handleInstallmentPaid']);
        Event::listen(InstallmentOverdue::class, [NotifyStudioOfDomainEvent::class, 'handleInstallmentOverdue']);

        Event::listen(NotificationSending::class, WithholdClientMail::class);

        WorkflowDraft::created(fn (WorkflowDraft $draft) => app(NotifyDraftWaiting::class)($draft));

        // AURIC-161 / AURIC-814: mark open drafts stale inside the same transaction
        // so no draft can slip out before the queued outbox worker runs.
        WorkflowEvent::created(function (WorkflowEvent $event) {
            if ($event->type === WorkflowEventType::StudioReplied) {
                DeliverWorkflowEvent::markDraftsStale($event->case_id, $event->occurred_at, WorkflowReason::StudioReplied);
            } elseif ($event->type === WorkflowEventType::CaseClosed) {
                DeliverWorkflowEvent::markDraftsStale($event->case_id, $event->occurred_at, WorkflowReason::CaseClosed);
            }

            DispatchWorkflowEvents::dispatch()->afterCommit();
        });

        // The Gate resolves users from the *default* guard, which ships as
        // `web`, while every staff session lives on `staff`. Left alone, every
        // policy would be asked about a null user — denying by accident rather
        // than by rule, which is the kind of security that stops working the
        // day someone adds a `before` callback.
        //
        // Set per surface rather than in config, because each surface has its
        // own guard and P2's portal will name a different one here.
        if (Surface::current() === Surface::ADMIN) {
            Auth::shouldUse('staff');
        }

        if (Surface::current() === Surface::PORTAL) {
            Auth::shouldUse('portal');
        }

        if (Surface::current() === Surface::API) {
            Auth::shouldUse('api');
        }

        // `artisan serve` forwards only a whitelist of variables to the PHP
        // processes it spawns, and APP_SURFACE is not on it — so a portal dev
        // server would read .env instead and quietly serve the admin routes,
        // which is exactly the confusion the surface seam exists to prevent.
        // Production passes the environment normally; this is local only.
        ServeCommand::$passthroughVariables[] = 'APP_SURFACE';

        // Same gap, found by M-00: REDIS_HOST isn't on the whitelist either,
        // so `dev-server.sh`'s `artisan serve` (started via `docker compose
        // run`, which does set it) fell back to .env's own 127.0.0.1 and
        // could never reach the redis service a job dispatched from the
        // browser needs. DB_HOST has the identical gap, silent only because
        // .env's own default happens to already say "postgres".
        ServeCommand::$passthroughVariables[] = 'REDIS_HOST';

        // One cookie name per surface. Two audiences sharing a cookie name on
        // one host is how a browser comes to offer a staff session to the
        // client portal — the guard would refuse it, but only after it had
        // already been sent.
        config([
            'session.cookie' => Surface::COOKIES[Surface::current()]
                ?? config('session.cookie'),
        ]);

        // Policies live in app/Policies for App\Models, but the CRM keeps its
        // models in its own namespace, so the pairs are stated rather than
        // guessed at by convention.
        Gate::policy(ClientCase::class, ClientCasePolicy::class);
        Gate::policy(Shoot::class, ShootPolicy::class);
        Gate::policy(Task::class, TaskPolicy::class);
        Gate::policy(InternalNote::class, InternalNotePolicy::class);
        Gate::policy(Lead::class, LeadPolicy::class);
        Gate::policy(Contact::class, ContactPolicy::class);
        Gate::policy(Package::class, PackagePolicy::class);
        Gate::policy(DocumentTemplate::class, DocumentTemplatePolicy::class);
        Gate::policy(TaskTemplate::class, TaskTemplatePolicy::class);
        Gate::policy(Stage::class, StagePolicy::class);
        Gate::policy(ProjectType::class, ProjectTypePolicy::class);
        Gate::policy(Gallery::class, GalleryPolicy::class);
        Gate::policy(FormTemplate::class, FormTemplatePolicy::class);

        // Filling a non-fillable attribute is silent by default, which turns a
        // factory state like withMfa() into a no-op that fails a test three tasks
        // later. Outside production, make it throw at the point of the mistake.
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());
    }

    private function registerDocumentsDisk(): void
    {
        if (config('filesystems.disks.documents.driver') === 'documents') {
            $missing = array_keys(array_filter([
                'DOCUMENTS_ENDPOINT' => blank(config('filesystems.disks.documents-bucket.endpoint')),
                'DOCUMENTS_ACCESS_KEY_ID' => blank(config('filesystems.disks.documents-bucket.key')),
                'DOCUMENTS_SECRET_ACCESS_KEY' => blank(config('filesystems.disks.documents-bucket.secret')),
            ]));

            if ($missing !== []) {
                throw new RuntimeException('DOCUMENTS_BUCKET is set, but these are missing: '.implode(', ', $missing));
            }
        }

        Storage::extend('documents', function ($app, array $config) {
            $adapter = new FallbackAdapter(Storage::disk($config['primary']), Storage::disk($config['fallback']));

            return new FilesystemAdapter(new Filesystem($adapter, $config), $adapter, $config);
        });
    }
}
