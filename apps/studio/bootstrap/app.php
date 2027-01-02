<?php

use App\Automation\Console\Commands\ActivateWaveOneWorkflowsCommand;
use App\Automation\Console\Commands\RecoverWorkflowRunsCommand;
use App\Automation\Console\Commands\RemindAlbumSelectionCommand;
use App\Automation\Console\Commands\RunStudioWorkflowsCommand;
use App\Automation\Console\Commands\StartYearlyWorkflowsCommand;
use App\Automation\Console\Commands\TickWorkflowRunsCommand;
use App\Automation\Console\Commands\WorkflowDraftStatsCommand;
use App\Automation\Jobs\DispatchWorkflowEvents;
use App\Crm\Console\Commands\RemindDueTasksCommand;
use App\Crm\Console\Commands\RemindStalledLeadsCommand;
use App\Crm\Console\Commands\SyncExternalCalendarsCommand;
use App\Engagement\Console\Commands\PollInboundMailbox;
use App\Gallery\Console\Commands\ImportLegacyGalleriesCommand;
use App\Gallery\Console\Commands\PurgeRemovedImagesCommand;
use App\Gallery\Console\Commands\RemindGalleryExpiryCommand;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\EnsureApiTokenScope;
use App\Http\Middleware\EnsureAudience;
use App\Http\Middleware\EnsureGalleryFeature;
use App\Http\Middleware\EnsureGalleryGate;
use App\Http\Middleware\EnsureGalleryImagePass;
use App\Http\Middleware\EnsureGalleryPass;
use App\Http\Middleware\EnsureIdempotentWrite;
use App\Http\Middleware\EnsureNoStaffExists;
use App\Http\Middleware\EnsurePortalCapability;
use App\Http\Middleware\EnsurePortalMaintenanceClosure;
use App\Http\Middleware\EnsurePortalSessionLifecycle;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\MarkSilentWrite;
use App\Http\Middleware\NoStoreWhenSignedIn;
use App\Http\Middleware\RequireStudioOnboarding;
use App\Integration\Console\Commands\CheckIntegrationsCommand;
use App\Integration\Console\Commands\CreateApiTokenCommand;
use App\Integration\Console\Commands\RevokeApiTokenCommand;
use App\Integration\Console\Commands\RotateIntegrationKeyCommand;
use App\Media\Console\Commands\ListOrphanedFiles;
use App\Media\Console\Commands\MoveDocuments;
use App\Media\Console\Commands\ReapIncompleteMultipartUploads;
use App\Migration\Console\Commands\CutoverRestoreCommand;
use App\Migration\Console\Commands\CutoverSnapshotCommand;
use App\Models\StudioSettings;
use App\Notifications\Console\Commands\BuildMailTemplatesCommand;
use App\Notifications\Console\Commands\SendTelegramBundlesCommand;
use App\Notifications\Console\Commands\SetTelegramWebhookCommand;
use App\Payments\Console\Commands\DetectOverdueInstallmentsCommand;
use App\Portal\Support\ReturnTo;
use App\Privacy\Console\Commands\DeleteDueStudio;
use App\Privacy\Console\Commands\EraseExpiredInquiries;
use App\Quotes\Console\Commands\ExpireQuotesCommand;
use App\Releases\Console\Commands\FetchReleasesCommand;
use App\Staff\Console\Commands\RemindOnboardingCommand;
use App\Staff\Console\Commands\SendMorningBriefingCommand;
use App\Staff\Console\Commands\SendStudioDigestsCommand;
use App\Support\SettingsAccessDeniedException;
use App\Support\Surface;
use Aws\Exception\AwsException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Sentry\Laravel\Integration as SentryIntegration;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: fn () => Surface::registerRoutes(),
    )
    // Domain commands live beside the feature they belong to (App\Payments\
    // Console\Commands, matching Actions/Events/Http\Controllers everywhere
    // else in this codebase) rather than in the conventional app/Console/
    // Commands, which this codebase has never used — so each has to be named
    // here explicitly; nothing in that directory is auto-discovered.
    ->withCommands([
        DetectOverdueInstallmentsCommand::class,
        ExpireQuotesCommand::class,
        ReapIncompleteMultipartUploads::class,
        MoveDocuments::class,
        ListOrphanedFiles::class,
        ImportLegacyGalleriesCommand::class,
        RemindGalleryExpiryCommand::class,
        RemindAlbumSelectionCommand::class,
        PurgeRemovedImagesCommand::class,
        CutoverSnapshotCommand::class,
        CutoverRestoreCommand::class,
        PollInboundMailbox::class,
        CreateApiTokenCommand::class,
        RevokeApiTokenCommand::class,
        CheckIntegrationsCommand::class,
        RotateIntegrationKeyCommand::class,
        BuildMailTemplatesCommand::class,
        RemindOnboardingCommand::class,
        SendMorningBriefingCommand::class,
        SendStudioDigestsCommand::class,
        DeleteDueStudio::class,
        EraseExpiredInquiries::class,
        RemindDueTasksCommand::class,
        RemindStalledLeadsCommand::class,
        SyncExternalCalendarsCommand::class,
        RecoverWorkflowRunsCommand::class,
        TickWorkflowRunsCommand::class,
        StartYearlyWorkflowsCommand::class,
        RunStudioWorkflowsCommand::class,
        ActivateWaveOneWorkflowsCommand::class,
        WorkflowDraftStatsCommand::class,
        FetchReleasesCommand::class,
        SendTelegramBundlesCommand::class,
        SetTelegramWebhookCommand::class,
    ])
    ->withSchedule(function (Schedule $schedule) {
        // G-01a's one lifecycle rule (issue #50) — see the command's own
        // docblock for why this is a schedule entry rather than a bucket
        // lifecycle policy. The `scheduler` service in
        // docker-compose.coolify.yml is what runs these in a deployment.
        $schedule->command(ReapIncompleteMultipartUploads::class)->daily();

        // E-12's inbound half. Every minute, without overlapping: a slow pass
        // must not have a second one reading the same unread messages behind
        // it. Harmless if it did — ingest is idempotent on Message-ID — but
        // two IMAP sessions against one mailbox is a way to get locked out.
        $schedule->command(PollInboundMailbox::class)
            ->everyMinute()
            ->withoutOverlapping()
            ->createMutexNameUsing(fn () => 'mail-poll-inbound');
        $schedule->command(PollInboundMailbox::class, ['--recover-seen'])
            ->hourly()
            ->withoutOverlapping()
            ->createMutexNameUsing(fn () => 'mail-poll-inbound');

        // AURIC-157: a run whose worker died stays leased until this picks it up.
        $schedule->command(RecoverWorkflowRunsCommand::class)->everyMinute()->withoutOverlapping();

        // AURIC-158: wakes due runs. Safe on several instances (SKIP LOCKED);
        // withoutOverlapping only keeps a slow pass from stacking processes.
        $schedule->command(TickWorkflowRunsCommand::class)->everyMinute()->withoutOverlapping();

        // AURIC-150: today's yearly runs, on the studio's calendar day.
        $schedule->command(StartYearlyWorkflowsCommand::class)
            ->dailyAt('05:30')
            ->timezone(rescue(
                fn () => StudioSettings::current()->localTimezone(),
                config('app.timezone'),
                report: false,
            ));

        // AURIC-151: the studio's own quarterly, yearly and campaign tasks.
        $schedule->command(RunStudioWorkflowsCommand::class)
            ->dailyAt('05:30')
            ->timezone(rescue(
                fn () => StudioSettings::current()->localTimezone(),
                config('app.timezone'),
                report: false,
            ));

        // AURIC-161: delivers outbox events whose queued dispatch was lost.
        $schedule->job(new DispatchWorkflowEvents)->everyMinute();

        // AURIC-145: the Telegram events the studio set to "Stündlich gebündelt".
        $schedule->command(SendTelegramBundlesCommand::class)->hourly();
    })
    ->withMiddleware(function (Middleware $middleware) {
        // Every deployed surface sits behind a reverse proxy that terminates
        // TLS (Coolify's, see docker-compose.coolify.yml), so without this the
        // framework sees plain HTTP: url() would emit http:// links into
        // contract and gallery mails, and a secure session cookie would be
        // issued against a request Laravel believes is insecure. The proxy is
        // the only thing that can reach these containers — the published port
        // is the proxy's, not the app's — so trusting all of them is trusting
        // exactly one hop.
        $middleware->trustProxies(at: '*');

        // F-11: ahead of everything else in the stack, on all three
        // surfaces, so a request id exists before the first line this
        // request logs — see App\Http\Middleware\AssignRequestId.
        $middleware->prepend(AssignRequestId::class);

        // Prepended, so a 404 from route model binding passes through it too.
        $middleware->web(prepend: [NoStoreWhenSignedIn::class]);
        $middleware->web(append: [
            EnsurePortalSessionLifecycle::class,
            HandleInertiaRequests::class,
        ]);

        $middleware->api(append: [
            MarkSilentWrite::class,
        ]);

        // #357: the Mercure hub reads these, not Laravel (LiveUpdate::subscribe()).
        $middleware->encryptCookies(except: ['__Secure-mercure_access_token', 'mercure_access_token', 'mercure_portal_access_token']);

        $middleware->redirectGuestsTo('/login');
        $middleware->redirectUsersTo(fn (Request $request) => match (true) {
            // AURIC-122: a signed-in client following a mail link to /anmelden?ziel=…
            $request->is('anmelden') => ReturnTo::sanitize($request->query(ReturnTo::PARAM)) ?? '/',
            ! $request->is('einrichtung') => '/',
            ! StudioSettings::current()->onboardingCompleted() => '/einrichtung/studio',
            default => '/',
        });

        // N-04: the MCP client calls this directly, off-browser — it holds
        // no session and so no CSRF token to present. The authorization code
        // and PKCE verifier OAuthTokenController checks are the credential
        // that route's CSRF token would otherwise have been.
        $middleware->validateCsrfTokens(except: ['oauth/token', 'oauth/register']);

        $middleware->alias([
            'setup' => EnsureNoStaffExists::class,
            'onboarding' => RequireStudioOnboarding::class,
            'audience' => EnsureAudience::class,
            'scope' => EnsureApiTokenScope::class,
            'idempotent' => EnsureIdempotentWrite::class,
            'portal.maintenance' => EnsurePortalMaintenanceClosure::class,
            'portal.capability' => EnsurePortalCapability::class,
            'gallery.gate' => EnsureGalleryGate::class,
            'gallery.pass' => EnsureGalleryPass::class,
            'gallery.image-pass' => EnsureGalleryImagePass::class,
            'gallery.feature' => EnsureGalleryFeature::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // F-11: reports every unhandled exception to GlitchTip (a no-op
        // with no network call while SENTRY_LARAVEL_DSN is empty — see
        // config/sentry.php). Queued job failures go through the same
        // report() call, via Illuminate\Queue\Worker.
        SentryIntegration::handles($exceptions);

        // The api surface has no HTML client: the gallery viewer's fetch
        // sends no Accept header and choked on the framework's error page.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => Surface::current() === Surface::API || $request->expectsJson());

        // Rendering does not stop reporting: the storage failure still
        // reaches GlitchTip, the browser just gets a 503 it can show.
        $exceptions->render(function (AwsException $exception, Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            return response()->json(['message' => __('gallery.storage_unreachable')], 503);
        });

        /*
         * The two closed doors a client actually meets, on the surface they
         * meet them on. Every "not yours" on the portal is a 404 by design
         * (see CaseController), and a client who follows a stale link out
         * of a two-year-old mail was landing on the framework's bare white
         * page with the studio's name nowhere on it.
         *
         * Only the portal, and only these two: a 500 in local development
         * has to stay the framework's own page, or debugging the portal
         * means reading a friendly sentence instead of a stack trace.
         */
        $exceptions->respond(function (SymfonyResponse $response, Throwable $exception, Request $request) {
            $handled = [403, 404];
            $status = $response->getStatusCode();

            if (! in_array($status, $handled, true)) {
                return $response;
            }

            // An API client asking for JSON gets JSON. Inertia's own XHR is
            // not that, and Inertia::render answers it in its own protocol.
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return $response;
            }

            if (Surface::current() === Surface::PORTAL) {
                // Route model binding throws before HandleInertiaRequests runs —
                // it is appended to the `web` group, behind SubstituteBindings —
                // so the root view this surface uses has to be named again here
                // rather than assumed to have been set.
                Inertia::setRootView('app-'.Surface::PORTAL);
                Inertia::share(app(HandleInertiaRequests::class)->share($request));

                return Inertia::render('Error', ['status' => $status])
                    ->toResponse($request)
                    ->setStatusCode($status);
            }

            if (Surface::current() === Surface::ADMIN && $request->isMethod('GET') && $request->hasSession() && $request->user('staff') !== null) {
                $isSettingsDenied = $exception instanceof SettingsAccessDeniedException;
                $forbidden = $status === 403 || $isSettingsDenied;
                $area = $isSettingsDenied
                    ? 'settings'
                    : ($request->is('team', 'team/*') ? 'team' : null);

                Inertia::setRootView('app-'.Surface::ADMIN);
                Inertia::share(app(HandleInertiaRequests::class)->share($request));

                return Inertia::render('Error', [
                    'status' => $status,
                    'forbidden' => $forbidden,
                    'area' => $area,
                ])
                    ->toResponse($request)
                    ->setStatusCode($status);
            }

            return $response;
        });
    })->create();
