<?php

use App\Automation\Http\Controllers\AutomationDraftController;
use App\Automation\Http\Controllers\CampaignController;
use App\Automation\Http\Controllers\CaseWorkflowLogController;
use App\Automation\Http\Controllers\WorkflowDraftController;
use App\Automation\Http\Controllers\WorkflowEditorController;
use App\Automation\Http\Controllers\WorkflowModeController;
use App\Automation\Http\Controllers\WorkflowRunRetryController;
use App\Automation\Http\Controllers\WorkflowRunsController;
use App\Automation\Http\Controllers\WorkflowTemplateController;
use App\Catalog\Http\Controllers\PackageController;
use App\Catalog\Http\Controllers\PackageImportController;
use App\Catalog\Http\Controllers\ServiceSuggestionController;
use App\Contracts\Http\Controllers\ContractController;
use App\Contracts\Http\Controllers\ContractIndexController;
use App\Contracts\Http\Controllers\ContractSignerController;
use App\Crm\Http\Controllers\AvailabilityController;
use App\Crm\Http\Controllers\CalendarController;
use App\Crm\Http\Controllers\CardDavController;
use App\Crm\Http\Controllers\CaseController;
use App\Crm\Http\Controllers\CaseSearchController;
use App\Crm\Http\Controllers\ContactConsentController;
use App\Crm\Http\Controllers\ContactController;
use App\Crm\Http\Controllers\ContactImportController;
use App\Crm\Http\Controllers\ContactMergeController;
use App\Crm\Http\Controllers\ContactSearchController;
use App\Crm\Http\Controllers\CrewController;
use App\Crm\Http\Controllers\FormInstanceController;
use App\Crm\Http\Controllers\FormTemplateController;
use App\Crm\Http\Controllers\InquiryCaptureController;
use App\Crm\Http\Controllers\InternalNoteController;
use App\Crm\Http\Controllers\LeadBoardController;
use App\Crm\Http\Controllers\LeadBookingController;
use App\Crm\Http\Controllers\LeadCaseController;
use App\Crm\Http\Controllers\LeadContactController;
use App\Crm\Http\Controllers\LeadStageController;
use App\Crm\Http\Controllers\PaletteSearchController;
use App\Crm\Http\Controllers\ProjectFieldController;
use App\Crm\Http\Controllers\ProjectTypeController;
use App\Crm\Http\Controllers\RecurringDateController;
use App\Crm\Http\Controllers\ShootController;
use App\Crm\Http\Controllers\ShotListItemController;
use App\Crm\Http\Controllers\StageController;
use App\Crm\Http\Controllers\TaskBoardController;
use App\Crm\Http\Controllers\TaskController;
use App\Crm\Http\Controllers\TaskTemplateController;
use App\Crm\Http\Controllers\TimelineController;
use App\Crm\Http\Controllers\VoucherController;
use App\Crm\Models\Contact;
use App\Documents\Enums\LegacyDocumentType;
use App\Documents\Http\Controllers\DocumentTemplateController;
use App\Documents\Http\Controllers\DocumentViewController;
use App\Documents\Http\Controllers\LegacyDocumentController;
use App\Engagement\Http\Controllers\InboxController;
use App\Engagement\Http\Controllers\ThreadController;
use App\Gallery\Http\Controllers\AssetCommentReplyController;
use App\Gallery\Http\Controllers\AssetHideController;
use App\Gallery\Http\Controllers\GalleryAssetController;
use App\Gallery\Http\Controllers\GalleryFavoritesTaskController;
use App\Gallery\Http\Controllers\GalleryIndexController;
use App\Gallery\Http\Controllers\GalleryLightroomExportController;
use App\Gallery\Http\Controllers\GalleryListAcceptController;
use App\Gallery\Http\Controllers\GalleryListExportController;
use App\Gallery\Http\Controllers\GalleryListReopenController;
use App\Gallery\Http\Controllers\GalleryPrereleaseController;
use App\Gallery\Http\Controllers\GalleryPresetController;
use App\Gallery\Http\Controllers\GalleryPreviewController;
use App\Gallery\Http\Controllers\GalleryPublicationController;
use App\Gallery\Http\Controllers\GalleryRecordController;
use App\Gallery\Http\Controllers\GallerySetController;
use App\Gallery\Http\Controllers\ProjectGalleryController;
use App\Gallery\Models\Gallery;
use App\Help\Http\Controllers\HelpController;
use App\Integration\Http\Controllers\OAuthAuthorizationController;
use App\Integration\Http\Controllers\OAuthClientRegistrationController;
use App\Integration\Http\Controllers\OAuthMetadataController;
use App\Integration\Http\Controllers\OAuthTokenController;
use App\Integration\Http\Controllers\StudioIntegrationController;
use App\Media\Http\Controllers\FailedAssetController;
use App\Media\Http\Controllers\MultipartUploadController;
use App\Media\Http\Controllers\UploadPrecheckController;
use App\Notifications\Http\Controllers\TelegramController;
use App\Notifications\Http\Controllers\TelegramWebhookController;
use App\Payments\Http\Controllers\CreditNoteImportController;
use App\Payments\Http\Controllers\InvoiceController;
use App\Payments\Http\Controllers\InvoiceExportController;
use App\Payments\Http\Controllers\InvoiceImportController;
use App\Payments\Http\Controllers\PaymentInstallmentController;
use App\Payments\Http\Controllers\PaymentPlanController;
use App\Privacy\Http\Controllers\ContactDsgvoController;
use App\Quotes\Http\Controllers\QuoteCalculationController;
use App\Quotes\Http\Controllers\QuoteController;
use App\Quotes\Http\Controllers\QuoteImportController;
use App\Releases\Http\Controllers\ReleaseController;
use App\Reporting\Http\Controllers\ReportController;
use App\Settings\Http\Controllers\AuditLogController;
use App\Settings\Http\Controllers\ContractSettingsController;
use App\Settings\Http\Controllers\DataExportController;
use App\Settings\Http\Controllers\GallerySettingsController;
use App\Settings\Http\Controllers\NumberRangeController;
use App\Settings\Http\Controllers\PaymentSettingsController;
use App\Settings\Http\Controllers\PortalSettingsController;
use App\Settings\Http\Controllers\RetentionController;
use App\Settings\Http\Controllers\SettingsOverviewController;
use App\Settings\Http\Controllers\StudioClosureController;
use App\Settings\Http\Controllers\StudioDeletionController;
use App\Settings\Http\Controllers\StudioExportController;
use App\Settings\Http\Controllers\StudioOnboardingController;
use App\Settings\Http\Controllers\StudioSettingsController;
use App\Staff\Http\Controllers\AbsenceController;
use App\Staff\Http\Controllers\ApiTokenController;
use App\Staff\Http\Controllers\DashboardController;
use App\Staff\Http\Controllers\DevLoginController;
use App\Staff\Http\Controllers\EmailVerificationController;
use App\Staff\Http\Controllers\InvitationController;
use App\Staff\Http\Controllers\MfaChallengeController;
use App\Staff\Http\Controllers\MfaEnrollmentController;
use App\Staff\Http\Controllers\NotificationController;
use App\Staff\Http\Controllers\OAuthConnectionController;
use App\Staff\Http\Controllers\OwnershipController;
use App\Staff\Http\Controllers\PasskeyController;
use App\Staff\Http\Controllers\PasskeySessionController;
use App\Staff\Http\Controllers\PasswordResetController;
use App\Staff\Http\Controllers\ProfileController;
use App\Staff\Http\Controllers\SessionController;
use App\Staff\Http\Controllers\SetupController;
use App\Staff\Http\Controllers\StaffRoleController;
use App\Templates\Http\Controllers\TemplateHubController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// A full authentication bypass for local inspection — no password, no MFA
// challenge. Registered only here, so in every other environment the URL has
// no controller behind it at all. DevLoginController aborts on the same
// condition, and the login page hides its button on it. See that class.
if (app()->environment('local')) {
    Route::post('/dev-login', DevLoginController::class)->name('dev.login');
}

// The calendar subscription feed. Public by necessity — a calendar app cannot
// hold a session — and authenticated by the token in the path, which opens
// exactly one person's own shooting schedule and nothing else. Listed in the
// audience matrix's PUBLIC_ROUTES, so it stays a decision rather than an
// omission.
Route::get('/kalender/{token}/shootings.ics', [CalendarController::class, 'feed'])
    ->name('calendar.feed');

// The address book for a phone's CardDAV account. Public for the same reason —
// a phone cannot hold a session — and authenticated by Basic credentials on
// every request. Listed in the audience matrix's PUBLIC_ROUTES.
Route::match(CardDavController::METHODS, '/.well-known/carddav', [CardDavController::class, 'wellKnown'])
    ->withoutMiddleware('web');
Route::match(CardDavController::METHODS, '/dav/{path?}', CardDavController::class)
    ->where('path', '.*')
    ->withoutMiddleware('web')
    ->name('carddav');

// AURIC-145: Telegram calls this directly. The secret header set by
// telegram:set-webhook is the credential; see TelegramWebhookController.
Route::post('/telegram/webhook', TelegramWebhookController::class)
    ->withoutMiddleware('web')
    ->name('telegram.webhook');

// N-04: the MCP HTTP transport's token exchange. Called by the MCP client
// directly, off-browser — no staff cookie, so no `audience:staff`, and no
// CSRF token, so this path is named in bootstrap/app.php's
// validateCsrfTokens(except:) list. The single-use authorization code and
// its PKCE verifier are the credential; see OAuthTokenController's own doc
// comment for why that is enough without a client_secret.
Route::post('/oauth/token', [OAuthTokenController::class, 'store'])->name('oauth.token');

// N-04: RFC 7591. Open by design — a remote MCP client is given no client_id
// to paste, so refusing anonymous registration means refusing the client. A
// row grants nothing on its own; every capability still comes from a staff
// member approving the consent screen. Throttled because an unauthenticated
// POST that writes a row is otherwise a free table.
Route::post('/oauth/register', [OAuthClientRegistrationController::class, 'store'])
    ->middleware('throttle:10,1')
    ->name('oauth.register');

// N-04's discovery document (RFC 8414). A static description of the three
// routes above, read before any credential exists — necessarily public, and
// carrying nothing a reader could not already infer from the route table.
// RFC 9728's companion is served by packages/mcp, at the resource it
// describes.
Route::get('/.well-known/oauth-authorization-server', OAuthMetadataController::class)
    ->name('oauth.metadata.authorization-server');

Route::middleware(['guest:staff', 'setup'])->group(function () {
    Route::get('/einrichtung', [SetupController::class, 'create'])->name('setup');
    Route::post('/einrichtung', [SetupController::class, 'store']);
});

// Staff surface. Session-authenticated, Inertia-rendered, never public.
Route::middleware('guest:staff')->group(function () {
    Route::get('/login', [SessionController::class, 'create'])->name('login');
    Route::post('/login', [SessionController::class, 'store']);
    Route::post('/login/passkey/optionen', [PasskeySessionController::class, 'options']);
    Route::post('/login/passkey', [PasskeySessionController::class, 'store']);

    // The challenge runs between password and session: authenticated by the
    // pending-user session key, not by the staff guard.
    Route::get('/auth/mfa', [MfaChallengeController::class, 'create']);
    Route::post('/auth/mfa', [MfaChallengeController::class, 'store']);

    // Reached by someone with no account yet, so necessarily outside the
    // audience — the token in the path is what authorises them, and accepting
    // lands on MFA enrollment like every other staff account.
    Route::get('/einladung/{token}', [InvitationController::class, 'create'])->name('invitations.accept');
    Route::post('/einladung/{token}', [InvitationController::class, 'accept']);

    // Reset proves control of an inbox and nothing more: it signs nobody in
    // and never touches the second factor.
    Route::get('/passwort/vergessen', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/passwort/vergessen', [PasswordResetController::class, 'email']);
    Route::get('/passwort/neu/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/passwort/neu', [PasswordResetController::class, 'update'])->name('password.update');
});

// Neither guest nor staff: the person following it is reading the new inbox,
// which may not be the browser holding the session.
Route::get('/profil/e-mail-bestaetigen/{token}', [ProfileController::class, 'confirmEmail'])
    ->name('profile.email.confirm');

// Same reasoning as profile.email.confirm just above: the mail is as likely
// opened on a phone with no session as in the browser that requested it.
Route::get('/e-mail-bestaetigen/{token}', [EmailVerificationController::class, 'confirm']);

Route::middleware('audience:staff')->group(function () {
    Route::post('/logout', [SessionController::class, 'destroy']);

    Route::get('/auth/mfa/enroll', [MfaEnrollmentController::class, 'create']);
    Route::post('/auth/mfa/confirm', [MfaEnrollmentController::class, 'confirm']);
    Route::get('/auth/mfa/recovery-codes', [MfaEnrollmentController::class, 'recoveryCodes']);

    Route::get('/einrichtung/studio', [StudioOnboardingController::class, 'show'])->name('onboarding');
    Route::post('/einrichtung/studio/abschluss', [StudioOnboardingController::class, 'complete']);

    Route::post('/einrichtung/e-mail-bestaetigen', [EmailVerificationController::class, 'confirmCode']);

    Route::middleware('onboarding')->group(function () {
        Route::get('/', DashboardController::class)->name('dashboard');

        // N-04: the consent screen — approving it hands out a token scoped
        // to this person's own capabilities, same as every other sensitive
        // staff screen below.
        Route::get('/oauth/authorize', [OAuthAuthorizationController::class, 'create'])->name('oauth.authorize');
        Route::post('/oauth/authorize', [OAuthAuthorizationController::class, 'store'])->name('oauth.authorize.store');

        // Above /kontakte/{contact} and /vertraege/{contract}, or "dokumente" binds as an id.
        Route::prefix('/{section}/dokumente')->whereIn('section', LegacyDocumentType::sections())->group(function () {
            Route::post('/', [LegacyDocumentController::class, 'store'])->name('legacy-documents.store');
            Route::post('/{legacyDocument}/datei', [LegacyDocumentController::class, 'storeFile'])->name('legacy-documents.file.store');
            Route::get('/{legacyDocument}/datei', [LegacyDocumentController::class, 'file'])->name('legacy-documents.file');
            Route::delete('/{legacyDocument}', [LegacyDocumentController::class, 'destroy'])->name('legacy-documents.destroy');
        });

        // German paths, English route names: the UI reads in one language and
        // the code reads in the other, and neither has to translate the other.
        //
        // /kontakte/suche stays above any /kontakte/{contact} route, or Laravel
        // binds "suche" as a contact public id and answers 404.
        Route::get('/kontakte/suche', ContactSearchController::class)->name('contacts.search');
        Route::get('/suche', PaletteSearchController::class)->name('palette.search');
        Route::get('/kontakte/neu', [ContactController::class, 'create'])->name('contacts.create');
        Route::get('/kontakte/import', [ContactImportController::class, 'create'])->name('contacts.import');
        Route::post('/kontakte/import/vorschau', [ContactImportController::class, 'preview'])->name('contacts.import.preview');
        Route::post('/kontakte/import', [ContactImportController::class, 'store'])->name('contacts.import.store');
        Route::get('/kontakte', [ContactController::class, 'index'])->name('contacts.index');
        Route::post('/kontakte', [ContactController::class, 'store'])->name('contacts.store');
        Route::get('/kontakte/{contact}', [ContactController::class, 'edit'])->name('contacts.edit');
        Route::patch('/kontakte/{contact}', [ContactController::class, 'update'])->name('contacts.update');
        Route::post('/kontakte/{contact}/einwilligungen', ContactConsentController::class)->name('contacts.consents.store');
        Route::get('/kontakte/{contact}/zusammenfuehren/{other}', [ContactMergeController::class, 'show'])
            ->name('contacts.merge.show');
        Route::post('/kontakte/{contact}/zusammenfuehren', [ContactMergeController::class, 'store'])
            ->name('contacts.merge.store');
        // P-09 (#228). This contact's departures from the studio's portal
        // defaults. Per contact, never per project: an event venue with forty
        // dates a year is set up once, not forty times.
        Route::patch('/kontakte/{contact}/portal', [ContactController::class, 'updatePortalOverrides'])
            ->name('contacts.portal.update');

        // P-09 (#228): mints a single-use, expiring preview link and sends
        // the staff member to it. POST rather than a link in the page: a live
        // credential rendered into a prop is one in a browser history and in
        // a screenshot.
        // Was das Studio diesem Kunden einzeln vorschlaegt — das Regal
        // dagegen steht am Paket und gilt fuer alle.
        Route::post('/kontakte/{contact}/leistungen', [ServiceSuggestionController::class, 'store'])
            ->name('contacts.suggestions.store');
        Route::delete('/kontakte/{contact}/leistungen/{serviceSuggestion}', [ServiceSuggestionController::class, 'destroy'])
            ->name('contacts.suggestions.destroy');

        Route::post('/kontakte/{contact}/portal-vorschau', [ContactController::class, 'previewPortal'])
            ->name('contacts.portal.preview');

        Route::post('/kontakte/{contact}/portal-zugang/widerruf', [ContactController::class, 'revokePortalAccess'])
            ->name('contacts.portal-access.revoke');
        Route::post('/kontakte/{contact}/mail-links/sperren', [ContactController::class, 'revokeDeepLinks'])
            ->name('contacts.deep-links.revoke');
        Route::get('/kontakte/{contact}/portal-zugang/senden', [ContactController::class, 'composePortalAccess'])
            ->name('contacts.portal-access.compose');
        Route::post('/kontakte/{contact}/portal-zugang/versenden', [ContactController::class, 'sendPortalAccess'])
            ->name('contacts.portal-access.send');

        // X-04: DSGVO subject-access export and deletion. Owner-only
        // (Capability::ManageDsgvo) — see ContactDsgvoController's own
        // doc comment.
        Route::get('/kontakte/{contact}/dsgvo/export', [ContactDsgvoController::class, 'export'])
            ->name('contacts.dsgvo.export');
        Route::post('/kontakte/{contact}/dsgvo/loeschen', [ContactDsgvoController::class, 'erase'])
            ->name('contacts.dsgvo.erase');

        Route::get('/verfuegbarkeit', AvailabilityController::class)->name('availability.show');

        // /pakete/neu stays above /pakete/{package} for the same reason
        // /anfragen/neu stays above /anfragen/{case}/stufe.
        Route::get('/pakete', [PackageController::class, 'index'])->name('packages.index');
        Route::get('/pakete/neu', [PackageController::class, 'create'])->name('packages.create');
        Route::post('/pakete', [PackageController::class, 'store'])->name('packages.store');
        Route::get('/pakete/import', [PackageImportController::class, 'create'])->name('packages.import');
        Route::post('/pakete/import/vorschau', [PackageImportController::class, 'preview'])->name('packages.import.preview');
        Route::post('/pakete/import', [PackageController::class, 'store'])->name('packages.import.store');
        Route::get('/pakete/{package}', [PackageController::class, 'edit'])->name('packages.edit');
        Route::patch('/pakete/{package}', [PackageController::class, 'update'])->name('packages.update');
        Route::delete('/pakete/{package}', [PackageController::class, 'destroy'])->name('packages.destroy');
        Route::post('/pakete/{package}/status', [PackageController::class, 'toggle'])->name('packages.toggle');
        Route::post('/pakete/{package}/duplizieren', [PackageController::class, 'duplicate'])->name('packages.duplicate');
        // Q-10: das Bild der Baustein-Kachel, am Katalogeintrag gepflegt —
        // das Angebot traegt spaeter nur die Kopie.
        Route::post('/pakete/{package}/positionen/{packageItem}/bild', [PackageController::class, 'uploadImage'])
            ->name('packages.items.image.store');
        Route::get('/pakete/{package}/positionen/{packageItem}/bild', [PackageController::class, 'image'])
            ->name('packages.items.image');
        // Q-10: die Schaufensterbilder des Reglerrasters, neben den
        // Stundenwerten gepflegt, die es illustriert.
        Route::post('/pakete/{package}/schaufenster', [PackageController::class, 'storeShowcase'])
            ->name('packages.showcase.store');
        Route::get('/pakete/{package}/schaufenster/{index}', [PackageController::class, 'showcase'])
            ->whereNumber('index')->name('packages.showcase');
        Route::delete('/pakete/{package}/schaufenster/{index}', [PackageController::class, 'destroyShowcase'])
            ->whereNumber('index')->name('packages.showcase.destroy');

        Route::get('/vorlagen', [TemplateHubController::class, 'index'])->name('templates.index');

        // /dokumentvorlagen/neu and /dokumentvorlagen/vorschau stay above
        // /dokumentvorlagen/{documentTemplate} for the same reason /pakete/neu
        // does. T-12 generalises M-01's /vertragsvorlagen into one screen
        // family covering every App\Documents\Enums\DocumentTemplateType.
        // Every kind of template is listed on /vorlagen (TemplateHubController).
        // What stays here is the editor and its writers.
        Route::redirect('/dokumentvorlagen', '/vorlagen?typ=dokumente')->name('document-templates.index');
        Route::get('/dokumentvorlagen/neu', [DocumentTemplateController::class, 'create'])->name('document-templates.create');
        Route::post('/dokumentvorlagen', [DocumentTemplateController::class, 'store'])->name('document-templates.store');
        Route::post('/dokumentvorlagen/email', [DocumentTemplateController::class, 'storeFromMail'])->name('document-templates.store-mail');
        Route::post('/dokumentvorlagen/vorschau', [DocumentTemplateController::class, 'preview'])
            ->name('document-templates.preview');
        Route::get('/dokumentvorlagen/{documentTemplate}', [DocumentTemplateController::class, 'edit'])
            ->name('document-templates.edit');
        Route::patch('/dokumentvorlagen/{documentTemplate}', [DocumentTemplateController::class, 'update'])
            ->name('document-templates.update');

        // T-11's inbox. The in_app transport has written rows since E-07;
        // this is the first screen that reads them.
        Route::get('/benachrichtigungen', [NotificationController::class, 'index'])
            ->name('notifications.index');
        Route::post('/benachrichtigungen/gelesen', [NotificationController::class, 'markRead'])
            ->name('notifications.read');

        // Was in welcher Version geliefert wurde. Ungated wie das Profil
        // darunter: alle laufen denselben Build.
        Route::get('/neuigkeiten', [ReleaseController::class, 'index'])->name('releases.index');
        Route::get('/neuigkeiten/{version}', [ReleaseController::class, 'show'])
            ->where('version', '[0-9]+\.[0-9]+\.[0-9]+')
            ->name('releases.show');

        // The person, not the studio — /einstellungen is the studio's, this
        // is the account whoever is signed in holds. Ungated: everybody with
        // a session has one.
        Route::get('/profil', [ProfileController::class, 'edit'])->name('profile.edit');
        Route::get('/profil/sicherheit', [ProfileController::class, 'edit'])->defaults('pane', 'sicherheit');
        Route::get('/profil/benachrichtigungen', [ProfileController::class, 'edit'])->defaults('pane', 'benachrichtigungen');
        Route::get('/profil/kalender', [ProfileController::class, 'edit'])->defaults('pane', 'kalender');
        Route::get('/profil/adressbuch', [ProfileController::class, 'edit'])->defaults('pane', 'adressbuch')
            ->can('viewAny', Contact::class);
        Route::post('/profil/adressbuch/passwort', [CardDavController::class, 'regenerate'])
            ->can('viewAny', Contact::class)
            ->name('carddav.regenerate');
        Route::patch('/profil', [ProfileController::class, 'update'])->name('profile.update');
        Route::patch('/profil/textgroesse', [ProfileController::class, 'updateTextSize'])->name('profile.text-size');
        Route::post('/profil/passkeys/optionen', [PasskeyController::class, 'options']);
        Route::post('/profil/passkeys', [PasskeyController::class, 'store']);
        Route::delete('/profil/passkeys/{passkey}', [PasskeyController::class, 'destroy']);
        Route::put('/profil/passwort', [ProfileController::class, 'updatePassword'])
            ->name('profile.password');
        Route::delete('/profil/sitzungen/{id}', [ProfileController::class, 'destroySession'])
            ->name('profile.sessions.destroy');
        Route::delete('/profil/sitzungen', [ProfileController::class, 'destroyOtherSessions'])
            ->name('profile.sessions.destroy-others');
        Route::post('/profil/wiederherstellungscodes', [ProfileController::class, 'regenerateRecoveryCodes'])
            ->name('profile.recovery-codes');
        Route::patch('/profil/benachrichtigungen', [ProfileController::class, 'updateNotifications'])
            ->name('profile.notifications');
        Route::redirect('/einstellungen/api-token', '/profil/api-token');
        Route::get('/profil/api-token', [ApiTokenController::class, 'index'])
            ->name('api-tokens.index');
        Route::post('/profil/api-token', [ApiTokenController::class, 'store'])
            ->name('api-tokens.store');
        Route::patch('/profil/api-token/{apiToken}', [ApiTokenController::class, 'update'])
            ->name('api-tokens.update');
        Route::delete('/profil/api-token/{apiToken}', [ApiTokenController::class, 'destroy'])
            ->name('api-tokens.destroy');
        Route::post('/profil/api-token/verbindungen', [OAuthConnectionController::class, 'store'])
            ->name('oauth-connections.store');
        Route::patch('/profil/api-token/verbindungen/{oauthClient}', [OAuthConnectionController::class, 'update'])
            ->name('oauth-connections.update');
        Route::delete('/profil/api-token/verbindungen/{oauthClient}', [OAuthConnectionController::class, 'destroy'])
            ->name('oauth-connections.destroy');

        Route::get('/team', [InvitationController::class, 'index'])->name('staff.index');
        Route::post('/team/einladungen', [InvitationController::class, 'store'])->name('staff.invite');
        Route::post('/team/einladungen/{invitation}/erneut', [InvitationController::class, 'resend'])
            ->name('staff.invitation.resend');
        Route::post('/team/einladungen/{invitation}/link', [InvitationController::class, 'link'])
            ->name('staff.invitation.link');
        Route::delete('/team/einladungen/{invitation}', [InvitationController::class, 'destroy'])
            ->name('staff.invitation.destroy');
        Route::post('/team/{user}/inhaber', [OwnershipController::class, 'update'])->name('staff.ownership');
        Route::patch('/team/{user}/rolle', [StaffRoleController::class, 'update'])->name('staff.role.update');

        // Suche und Artikel-JSON vor dem Platzhalter registriert, sonst
        // schluckt /hilfe/{slug} beide.
        Route::get('/hilfe', [HelpController::class, 'index'])->name('help.index');
        Route::get('/hilfe/suche', [HelpController::class, 'search'])->name('help.search');
        Route::get('/hilfe/artikel/{slug}', [HelpController::class, 'article'])->name('help.article');
        Route::get('/hilfe/{slug}', [HelpController::class, 'show'])->name('help.show');

        // E-12. Everything that arrived and did not thread itself, and the
        // addresses the studio hands out. Rotation posts here but is
        // authorised in RotateInboundSecret rather than by this route — see
        // that action's own doc comment for why the check is not on the
        // screen.
        Route::get('/posteingang', [InboxController::class, 'index'])->name('inbox.index');
        Route::post('/posteingang/{inboundMessage}/zuordnen', [InboxController::class, 'attach'])
            ->name('inbox.attach');
        Route::post('/posteingang/adresse-erneuern', [InboxController::class, 'rotate'])
            ->name('inbox.rotate');

        // P-04 (#223). A client's own thread that names no booking yet — the
        // same tray, the same movement, one level up from a single mail.
        // C-14 (#250): the reply and the "done" mark, from the screen the
        // conversation is read on. Thread-scoped, because a conversation that
        // names no booking still has to be answerable.
        Route::post('/posteingang/unterhaltung/{thread}/antwort', [InboxController::class, 'reply'])
            ->name('inbox.reply');
        Route::post('/posteingang/unterhaltung/{thread}/erledigt', [InboxController::class, 'close'])
            ->name('inbox.close');
        Route::post('/posteingang/unterhaltung/{thread}/zuordnen', [InboxController::class, 'file'])
            ->name('inbox.thread.file');
        Route::get('/posteingang/entwuerfe', [WorkflowDraftController::class, 'index'])
            ->name('workflow-drafts.index');
        Route::post('/posteingang/workflow-entwuerfe/{workflowDraft}/senden', [WorkflowDraftController::class, 'send'])
            ->name('workflow-drafts.send')
            ->missing(fn () => WorkflowDraftController::gone());
        Route::post('/posteingang/workflow-entwuerfe/{workflowDraft}/verwerfen', [WorkflowDraftController::class, 'discard'])
            ->name('workflow-drafts.discard')
            ->missing(fn () => WorkflowDraftController::gone());
        Route::post('/posteingang/workflow-entwuerfe/{workflowDraft}/erneuern', [WorkflowDraftController::class, 'renew'])
            ->name('workflow-drafts.renew')
            ->missing(fn () => WorkflowDraftController::gone());
        Route::post('/posteingang/workflow-entwuerfe/{workflowDraft}/ki', [WorkflowDraftController::class, 'improve'])
            ->name('workflow-drafts.improve')
            ->missing(fn () => WorkflowDraftController::gone());
        Route::get('/posteingang/entwuerfe/{automationRun}/senden', [AutomationDraftController::class, 'compose'])
            ->name('automation-drafts.compose');
        Route::post('/posteingang/entwuerfe/{automationRun}/versenden', [AutomationDraftController::class, 'send'])
            ->name('automation-drafts.send')
            ->missing(fn () => WorkflowDraftController::gone());
        Route::post('/posteingang/entwuerfe/{automationRun}/verwerfen', [AutomationDraftController::class, 'discard'])
            ->name('automation-drafts.discard')
            ->missing(fn () => WorkflowDraftController::gone());

        // S-13 + M-07. One screen: how the studio is doing, and what is
        // coming in. Gated on ViewAllCases inside the controller — these
        // are whole-book figures, and a per-role filtered aggregate would
        // mean something different depending who asked.
        Route::get('/auswertungen', ReportController::class)->name('reports.index');

        Route::get('/kalender', [CalendarController::class, 'index'])->name('calendar.index');
        Route::redirect('/kalender/einstellungen', '/profil/kalender')->name('calendar.settings');
        Route::post('/kalender/abo', [CalendarController::class, 'regenerate'])
            ->name('calendar.regenerate');
        Route::put('/kalender/extern', [CalendarController::class, 'external'])
            ->name('calendar.external');

        // T-10: per-person unavailability. Open to every role, not gated
        // behind ManageStaff like /team above — AbsenceController itself
        // decides "own row, or ManageCrew" per request, the same 200-not-404
        // shape /verfuegbarkeit above uses for whoever holds ManageLeads.
        Route::get('/abwesenheiten', [AbsenceController::class, 'index'])->name('absences.index');
        Route::post('/abwesenheiten', [AbsenceController::class, 'store'])->name('absences.store');
        Route::patch('/abwesenheiten/{absence}', [AbsenceController::class, 'update'])->name('absences.update');
        Route::delete('/abwesenheiten/{absence}', [AbsenceController::class, 'destroy'])->name('absences.destroy');

        Route::get('/einstellungen', SettingsOverviewController::class)->name('settings.index');
        Route::redirect('/einstellungen/marke', '/einstellungen/allgemein');
        Route::redirect('/einstellungen/rechtliche-einheit', '/einstellungen/allgemein');
        Route::get('/einstellungen/allgemein', [StudioSettingsController::class, 'edit'])->defaults('pane', 'general')->name('settings.general');
        Route::get('/einstellungen/email', [StudioSettingsController::class, 'edit'])->defaults('pane', 'email');
        Route::redirect('/einstellungen/rechnungsdaten', '/einstellungen/zahlung');
        Route::redirect('/einstellungen/dokumente', '/einstellungen/layout');
        Route::redirect('/einstellungen/belege', '/einstellungen/layout');
        Route::get('/einstellungen/zahlung', [StudioSettingsController::class, 'edit'])->defaults('pane', 'payment')->name('settings.payment');
        Route::get('/einstellungen/layout', [StudioSettingsController::class, 'edit'])->defaults('pane', 'receipts');
        Route::patch('/einstellungen', [StudioSettingsController::class, 'update'])->name('settings.update');
        Route::get('/einstellungen/anrede-vorschau', [StudioSettingsController::class, 'registerPreview'])->name('settings.register-preview');
        Route::get('/einstellungen/logo', [StudioSettingsController::class, 'logo'])->name('settings.logo');
        Route::patch('/einstellungen/ust', [StudioSettingsController::class, 'updateVat'])->name('settings.vat.update');
        Route::patch('/einstellungen/zahlung', [StudioSettingsController::class, 'updatePayment'])->name('settings.payment.update');
        Route::patch('/einstellungen/layout', [StudioSettingsController::class, 'updateReceipts'])->name('settings.receipts.update');
        Route::get('/einstellungen/layout/angebot-vorschau', [StudioSettingsController::class, 'previewQuoteLayout'])
            ->name('settings.receipts.quote-layout-preview');
        Route::get('/einstellungen/zahlung/rechnung-vorschau', [StudioSettingsController::class, 'previewInvoice'])
            ->name('settings.payment.invoice-preview');
        Route::get('/einstellungen/email/vorschau', [StudioSettingsController::class, 'previewMail'])->name('settings.mail.preview');
        Route::patch('/einstellungen/email', [StudioSettingsController::class, 'updateMail'])->name('settings.mail.update');

        Route::get('/einstellungen/nummernkreise', [NumberRangeController::class, 'index'])
            ->name('number-ranges.index');
        Route::patch('/einstellungen/nummernkreise/{numberRange}', [NumberRangeController::class, 'update'])
            ->name('number-ranges.update');

        Route::get('/einstellungen/rechnungen/export', InvoiceExportController::class)
            ->name('invoices.export');
        Route::get('/einstellungen/export', [DataExportController::class, 'index'])->name('settings.export');
        Route::get('/einstellungen/export/kontakte', [DataExportController::class, 'contacts'])->name('settings.export.contacts');
        Route::get('/einstellungen/export/projekte', [DataExportController::class, 'projects'])->name('settings.export.projects');
        Route::post('/einstellungen/export/archiv', [StudioExportController::class, 'store'])->name('settings.export.archive.store');
        Route::get('/einstellungen/export/archiv/{studioExport}', [StudioExportController::class, 'download'])
            ->middleware('signed')
            ->name('settings.export.archive.download');

        Route::get('/einstellungen/protokoll', [AuditLogController::class, 'index'])->name('settings.audit-log');

        // AURIC-172: status for every staff role and the workflow editor;
        // writes 404 without ManageSettings (StudioIntegrationController).
        Route::get('/einstellungen/ki', [StudioIntegrationController::class, 'edit'])->name('settings.ai');
        Route::get('/integrationen/status', [StudioIntegrationController::class, 'status'])->name('integrations.status');
        Route::put('/einstellungen/integrationen/{kind}', [StudioIntegrationController::class, 'update'])->name('settings.integrations.update');
        Route::post('/einstellungen/integrationen/{kind}/test', [StudioIntegrationController::class, 'test'])->name('settings.integrations.test');
        Route::delete('/einstellungen/integrationen/{kind}', [StudioIntegrationController::class, 'destroy'])->name('settings.integrations.destroy');

        Route::get('/einstellungen/aufbewahrung', [RetentionController::class, 'show'])->name('settings.retention');
        Route::patch('/einstellungen/aufbewahrung', [RetentionController::class, 'update'])->name('settings.retention.update');
        Route::post('/einstellungen/aufbewahrung/durchfuehren', [RetentionController::class, 'run'])->name('settings.retention.run');

        Route::get('/einstellungen/studio-loeschen', [StudioDeletionController::class, 'show'])->name('settings.deletion');
        Route::post('/einstellungen/studio-loeschen/code', [StudioDeletionController::class, 'code'])->name('settings.deletion.code');
        Route::post('/einstellungen/studio-loeschen', [StudioDeletionController::class, 'store'])->name('settings.deletion.store');
        Route::delete('/einstellungen/studio-loeschen', [StudioDeletionController::class, 'destroy'])->name('settings.deletion.destroy');

        Route::redirect('/einstellungen/verfuegbarkeit', '/schliesszeiten');
        Route::patch('/kalender/einstellungen/arbeitstage', [StudioClosureController::class, 'updateWorkingDays'])
            ->name('availability.working-days.update');
        Route::get('/schliesszeiten', [StudioClosureController::class, 'index'])
            ->name('studio-closures.index');
        Route::post('/schliesszeiten', [StudioClosureController::class, 'store'])
            ->name('studio-closures.store');
        Route::patch('/schliesszeiten/{studioClosure}', [StudioClosureController::class, 'update'])
            ->name('studio-closures.update');
        Route::delete('/schliesszeiten/{studioClosure}', [StudioClosureController::class, 'destroy'])
            ->name('studio-closures.destroy');
        Route::get('/aktionen', [CampaignController::class, 'index'])
            ->name('campaigns.index');
        Route::post('/aktionen', [CampaignController::class, 'store'])
            ->name('campaigns.store');
        Route::delete('/aktionen/{campaign}', [CampaignController::class, 'destroy'])
            ->name('campaigns.destroy');

        Route::get('/workflows', [WorkflowTemplateController::class, 'index'])
            ->name('automations.index');
        Route::post('/workflows', [WorkflowTemplateController::class, 'store'])
            ->name('workflows.store');
        Route::get('/einstellungen/telegram', [TelegramController::class, 'show'])->name('settings.telegram');
        Route::post('/einstellungen/telegram/verbinden', [TelegramController::class, 'connect'])->name('settings.telegram.connect');
        Route::delete('/einstellungen/telegram', [TelegramController::class, 'disconnect'])->name('settings.telegram.disconnect');
        Route::patch('/einstellungen/telegram', [TelegramController::class, 'update'])->name('settings.telegram.update');
        Route::patch('/workflows/pause', [WorkflowModeController::class, 'pause'])
            ->name('workflows.pause');
        Route::patch('/workflows/pflege-mails', [WorkflowModeController::class, 'careMails'])
            ->name('workflows.care-mails');
        Route::patch('/workflows/{workflowDefinition}', [WorkflowModeController::class, 'update'])
            ->name('workflows.update');
        Route::post('/workflows/{workflowDefinition}/fortsetzen', [WorkflowModeController::class, 'resume'])
            ->name('workflows.resume');
        Route::get('/workflows/{workflowDefinition}', [WorkflowEditorController::class, 'show'])
            ->name('workflows.edit');
        Route::get('/workflows/{workflowDefinition}/laeufe', WorkflowRunsController::class)
            ->name('workflows.runs');
        Route::post('/workflows/{workflowDefinition}/laeufe/{run}/wiederholen', WorkflowRunRetryController::class)
            ->name('workflows.runs.retry');
        Route::put('/workflows/{workflowDefinition}/entwurf', [WorkflowEditorController::class, 'saveDraft'])
            ->name('workflows.draft');
        Route::delete('/workflows/{workflowDefinition}/entwurf', [WorkflowEditorController::class, 'discardDraft'])
            ->name('workflows.draft.discard');
        Route::post('/workflows/{workflowDefinition}/veroeffentlichen', [WorkflowEditorController::class, 'publish'])
            ->name('workflows.publish');
        Route::post('/workflows/{workflowDefinition}/testlauf', [WorkflowEditorController::class, 'testRun'])
            ->name('workflows.test-run');
        Route::post('/workflows/{workflowDefinition}/vorschau', [WorkflowEditorController::class, 'preview'])
            ->name('workflows.preview');
        Route::post('/workflows/{workflowDefinition}/duplizieren', [WorkflowTemplateController::class, 'duplicate'])
            ->name('workflows.duplicate');
        Route::post('/workflows/{workflowDefinition}/zuruecksetzen', [WorkflowTemplateController::class, 'reset'])
            ->name('workflows.reset');
        Route::post('/workflows/{workflowDefinition}/standard-uebernehmen', [WorkflowTemplateController::class, 'applyStandard'])
            ->name('workflows.apply-standard');
        Route::post('/workflows/{workflowDefinition}/versionen/{version}/wiederherstellen', [WorkflowTemplateController::class, 'restore'])
            ->whereNumber('version')
            ->name('workflows.restore');
        Route::post('/workflows/{workflowDefinition}/standard-zuruecknehmen/{version}', [WorkflowTemplateController::class, 'undoStandard'])
            ->whereNumber('version')
            ->name('workflows.apply-standard.undo');
        Route::delete('/workflows/{workflowDefinition}', [WorkflowTemplateController::class, 'destroy'])
            ->name('workflows.destroy');

        Route::redirect('/einstellungen/automationen', '/workflows');
        Route::redirect('/einstellungen/workflows', '/workflows');
        Route::redirect('/einstellungen/workflows/{path}', '/workflows/{path}')->where('path', '.*');

        Route::redirect('/einstellungen/zahlungen', '/einstellungen/zahlung');
        Route::patch('/einstellungen/zahlung/stripe', [PaymentSettingsController::class, 'update'])
            ->name('settings.payments.update');

        // The studio's own funnel and the kinds of work it does. No page of
        // their own: the overlay that edits them opens over /anfragen and
        // /projekte, which is where the stages are read.
        Route::post('/stufen', [StageController::class, 'store'])
            ->name('stages.store');
        Route::patch('/stufen/reihenfolge', [StageController::class, 'reorder'])
            ->name('stages.reorder');
        Route::patch('/stufen/{stage}', [StageController::class, 'update'])
            ->name('stages.update');
        Route::delete('/stufen/{stage}', [StageController::class, 'destroy'])
            ->name('stages.destroy');

        Route::post('/projekttypen', [ProjectTypeController::class, 'store'])
            ->name('project-types.store');
        Route::patch('/projekttypen/{projectType}', [ProjectTypeController::class, 'update'])
            ->name('project-types.update');
        Route::delete('/projekttypen/{projectType}', [ProjectTypeController::class, 'destroy'])
            ->name('project-types.destroy');

        // C-25: what a project of that type carries. Under the type because
        // that is what owns them — there is no field without one.
        Route::post('/projekttypen/{projectType}/felder', [ProjectFieldController::class, 'store'])
            ->name('project-fields.store');
        Route::patch('/projekttypen/{projectType}/felder/reihenfolge', [ProjectFieldController::class, 'reorder'])
            ->name('project-fields.reorder');
        Route::patch('/projekttypen/{projectType}/felder/{projectField}', [ProjectFieldController::class, 'update'])
            ->name('project-fields.update');
        Route::delete('/projekttypen/{projectType}/felder/{projectField}', [ProjectFieldController::class, 'destroy'])
            ->name('project-fields.destroy');

        // T-14: its own controller and gate (ManageTasks, not ManageSettings —
        // see TaskTemplateController's doc comment), sitting in the settings
        // section the same way Numbering and Availability do.
        Route::redirect('/einstellungen/aufgabenvorlagen', '/vorlagen?typ=aufgaben')
            ->name('task-templates.index');
        Route::post('/einstellungen/aufgabenvorlagen', [TaskTemplateController::class, 'store'])
            ->name('task-templates.store');
        Route::patch('/einstellungen/aufgabenvorlagen/{taskTemplate}', [TaskTemplateController::class, 'update'])
            ->name('task-templates.update');
        Route::delete('/einstellungen/aufgabenvorlagen/{taskTemplate}', [TaskTemplateController::class, 'destroy'])
            ->name('task-templates.destroy');

        // E-01: FormTemplate builder — a questionnaire's questions, built
        // once and reused across projects. /neu stays above /{formTemplate}
        // for the same reason /pakete/neu does.
        Route::redirect('/einstellungen/fragebogen-vorlagen', '/vorlagen?typ=fragebogen')
            ->name('form-templates.index');
        Route::get('/einstellungen/fragebogen-vorlagen/neu', [FormTemplateController::class, 'create'])
            ->name('form-templates.create');
        Route::post('/einstellungen/fragebogen-vorlagen', [FormTemplateController::class, 'store'])
            ->name('form-templates.store');
        Route::get('/einstellungen/fragebogen-vorlagen/{formTemplate}', [FormTemplateController::class, 'edit'])
            ->name('form-templates.edit');
        Route::patch('/einstellungen/fragebogen-vorlagen/{formTemplate}', [FormTemplateController::class, 'update'])
            ->name('form-templates.update');
        Route::delete('/einstellungen/fragebogen-vorlagen/{formTemplate}', [FormTemplateController::class, 'destroy'])
            ->name('form-templates.destroy');

        Route::get('/einstellungen/vertraege', [ContractSettingsController::class, 'edit'])
            ->name('settings.contracts.edit');
        Route::patch('/einstellungen/vertraege', [ContractSettingsController::class, 'update'])
            ->name('settings.contracts.update');

        Route::get('/einstellungen/portal', [PortalSettingsController::class, 'edit'])
            ->name('settings.portal.edit');
        Route::get('/einstellungen/portal/vorschau', [PortalSettingsController::class, 'preview'])
            ->name('settings.portal.preview');
        Route::patch('/einstellungen/portal', [PortalSettingsController::class, 'update'])
            ->name('settings.portal.update');

        Route::get('/einstellungen/portal/kontakt', [PortalSettingsController::class, 'contact'])
            ->name('settings.portal.contact');
        Route::patch('/einstellungen/portal/kontakt', [PortalSettingsController::class, 'updateContact'])
            ->name('settings.portal.contact.update');
        Route::get('/einstellungen/portal/kontakt/bild', [PortalSettingsController::class, 'contactAvatar'])
            ->name('settings.portal.contact.avatar');
        Route::delete('/einstellungen/portal/kontakt/bild', [PortalSettingsController::class, 'destroyContactAvatar'])
            ->name('settings.portal.contact.avatar.destroy');

        Route::get('/einstellungen/impressum-agb', [PortalSettingsController::class, 'imprintTerms'])
            ->name('settings.imprint-terms');
        Route::patch('/einstellungen/impressum-agb', [PortalSettingsController::class, 'updateImprintTerms'])
            ->name('settings.imprint-terms.update');

        Route::get('/einstellungen/galerien', [GallerySettingsController::class, 'edit'])
            ->name('settings.galleries.edit');
        Route::patch('/einstellungen/galerien', [GallerySettingsController::class, 'update'])
            ->name('settings.galleries.update');
        Route::post('/einstellungen/galerien/wasserzeichen-logo', [GallerySettingsController::class, 'storeWatermarkLogo'])
            ->name('settings.galleries.watermark-logo.store');
        Route::get('/einstellungen/galerien/wasserzeichen-logo', [GallerySettingsController::class, 'watermarkLogo'])
            ->name('settings.galleries.watermark-logo');
        Route::delete('/einstellungen/galerien/wasserzeichen-logo', [GallerySettingsController::class, 'destroyWatermarkLogo'])
            ->name('settings.galleries.watermark-logo.destroy');

        Route::get('/einstellungen/galerie-vorlagen', [GallerySettingsController::class, 'edit'])
            ->name('gallery-presets.index');
        Route::post('/einstellungen/galerie-vorlagen', [GalleryPresetController::class, 'store'])
            ->name('gallery-presets.store');
        Route::patch('/einstellungen/galerie-vorlagen/{galleryPreset}', [GalleryPresetController::class, 'update'])
            ->name('gallery-presets.update');
        Route::patch('/einstellungen/galerie-vorlagen/{galleryPreset}/standard', [GalleryPresetController::class, 'markDefault'])
            ->name('gallery-presets.default');
        Route::delete('/einstellungen/galerie-vorlagen/{galleryPreset}', [GalleryPresetController::class, 'destroy'])
            ->name('gallery-presets.destroy');

        // /anfragen/neu stays above /anfragen/{case}/stufe for the same reason
        // /kontakte/suche stays above /kontakte/{contact}.
        Route::get('/anfragen/neu', [InquiryCaptureController::class, 'create'])->name('leads.create');
        Route::get('/anfragen', [LeadBoardController::class, '__invoke'])->name('leads.index');
        // The stage overlay has real addresses, the way a gallery's settings
        // do: the list renders underneath, the overlay opens on what the path
        // names.
        Route::get('/anfragen/einstellungen/stufen', [LeadBoardController::class, '__invoke'])
            ->defaults('pipeline', 'lead')
            ->name('leads.settings');
        // C-07 (#241): the view the user last chose, kept on the user.
        Route::post('/anfragen/ansicht', [LeadBoardController::class, 'chooseView'])
            ->name('leads.view');
        Route::post('/anfragen', [InquiryCaptureController::class, 'store'])->name('leads.store');
        // C-08 (#243): one inquiry beside the queue it came from. Below
        // /anfragen/neu and /anfragen/ansicht, which would otherwise bind as
        // a case id.
        Route::get('/anfragen/{case}', [LeadCaseController::class, 'show'])->name('leads.show')
            ->missing(fn (Request $request) => LeadCaseController::legacyRedirect($request));
        // C-10 (#245): editing is a state of the view, so it posts back to
        // the same case rather than to a screen of its own.
        Route::patch('/anfragen/{case}', [LeadCaseController::class, 'update'])->name('leads.update');
        Route::get('/anfragen/{case}/nachrichten', [LeadCaseController::class, 'show'])
            ->defaults('tab', 'messages')
            ->missing(fn (Request $request) => LeadCaseController::legacyRedirect($request))
            ->name('leads.messages');
        Route::get('/anfragen/{case}/info', [LeadCaseController::class, 'show'])
            ->defaults('tab', 'info')
            ->missing(fn (Request $request) => LeadCaseController::legacyRedirect($request))
            ->name('leads.info');
        Route::get('/anfragen/{case}/angebot', [LeadCaseController::class, 'show'])
            ->defaults('tab', 'quotes')
            ->missing(fn (Request $request) => LeadCaseController::legacyRedirect($request))
            ->name('leads.quote');
        // Wer sonst noch am Fall hängt. Bis hierher gab es das nur auf der
        // API-Oberfläche, und die schmale Spalte auf dem Bildschirm konnte
        // keinen Zeileneditor tragen.
        Route::post('/anfragen/{case}/kontakte', [LeadContactController::class, 'store'])
            ->name('leads.contacts.store');
        Route::delete('/anfragen/{case}/kontakte/{contact}', [LeadContactController::class, 'destroy'])
            ->name('leads.contacts.destroy');
        // AURIC-814: Direktantwort auf eine Anfrage.
        Route::get('/anfragen/{case}/antwort-vorschau', [LeadCaseController::class, 'replyPreview'])
            ->name('leads.reply-preview');
        Route::post('/anfragen/{case}/antworten', [LeadCaseController::class, 'reply'])
            ->name('leads.reply');
        // AURIC-815: Angenommenes Angebot in einem Schritt buchen.
        Route::get('/anfragen/{case}/buchung-vorschau', [LeadBookingController::class, 'preview'])
            ->name('leads.booking-preview');
        Route::post('/anfragen/{case}/buchen', [LeadBookingController::class, 'store'])
            ->name('leads.book');
        Route::post('/anfragen/{case}/schliessen', [LeadStageController::class, 'close'])
            ->name('leads.close');
        Route::post('/anfragen/{case}/wieder-oeffnen', [LeadStageController::class, 'reopen'])
            ->name('leads.reopen');
        Route::post('/anfragen/{case}/stufe', [LeadStageController::class, 'update'])
            ->name('leads.stage.update');

        // C-02 (#236): the list behind the sidebar's Projekte entry. Its own
        // path, not /auftraege: a booked project becomes an Auftrag, and
        // the list covers every project whether booked yet or not.
        Route::get('/projekte', [CaseController::class, 'index'])->name('projects.index');
        Route::get('/projekte/suche', CaseSearchController::class)->name('projects.search');
        Route::get('/auftraege/einstellungen/stufen', [CaseController::class, 'index'])
            ->defaults('pipeline', 'project')
            ->name('projects.settings.stages');
        Route::get('/auftraege/einstellungen/typen/{key}', [CaseController::class, 'index'])
            ->name('projects.settings.type');

        // The project screen. Shoot and crew mutations hang off /shootings
        // rather than under the project, because the shoot's public id already
        // identifies it and nesting would let the two disagree.
        Route::get('/auftraege/{case}', [CaseController::class, 'show'])->name('projects.show');
        // C-12 (#248): editing is a state of the screen, so it posts back to
        // the same record.
        Route::patch('/auftraege/{case}', [CaseController::class, 'update'])
            ->name('projects.update');
        Route::post('/auftraege/{case}/stufe', [CaseController::class, 'stage'])
            ->name('projects.stage');
        Route::get('/auftraege/{case}/info', [CaseController::class, 'info'])
            ->name('projects.info');
        Route::get('/auftraege/{case}/shootings', [CaseController::class, 'shoots'])
            ->name('projects.shoots');
        Route::get('/auftraege/{case}/aufgaben', [CaseController::class, 'tasks'])
            ->name('projects.tasks');
        Route::get('/auftraege/{case}/verlauf', [CaseController::class, 'history'])
            ->name('projects.history');
        Route::get('/auftraege/{case}/verlauf/eintraege', [CaseController::class, 'historyEntries'])
            ->name('projects.history.entries');
        Route::get('/auftraege/{case}/automationen', CaseWorkflowLogController::class)
            ->name('projects.workflows');
        Route::get('/auftraege/{case}/notizen', [CaseController::class, 'notes'])
            ->name('projects.notes');
        Route::get('/auftraege/{case}/galerien', [CaseController::class, 'galleries'])
            ->name('projects.galleries');
        Route::post('/auftraege/{case}/galerien', [ProjectGalleryController::class, 'store'])
            ->name('projects.galleries.store');
        Route::delete('/auftraege/{case}', [CaseController::class, 'destroy'])
            ->name('projects.destroy');
        Route::post('/auftraege/{case}/hauptkontakt', [LeadContactController::class, 'primary'])
            ->name('projects.primary-contact');
        Route::post('/auftraege/{case}/buchung', [CaseController::class, 'book'])
            ->name('projects.book');
        Route::post('/auftraege/{case}/abschluss', [CaseController::class, 'complete'])
            ->name('projects.complete');
        Route::delete('/auftraege/{case}/abschluss', [CaseController::class, 'reopen'])
            ->name('projects.reopen');
        Route::post('/auftraege/{case}/portal-sichtbarkeit', [CaseController::class, 'togglePortalVisibility'])
            ->name('projects.portal-visibility.toggle');
        Route::post('/auftraege/{case}/bewertung', [CaseController::class, 'toggleReviewMark'])
            ->name('projects.review-mark.toggle');
        Route::post('/auftraege/{case}/jahrestage', [RecurringDateController::class, 'store'])
            ->name('projects.recurring-dates.store');
        Route::delete('/auftraege/{case}/jahrestage/{recurringDate}', [RecurringDateController::class, 'destroy'])
            ->scopeBindings()
            ->name('projects.recurring-dates.destroy');
        Route::post('/auftraege/{case}/gutschein', [VoucherController::class, 'store'])
            ->name('projects.voucher.store');
        Route::put('/auftraege/{case}/gutschein', [VoucherController::class, 'update'])
            ->name('projects.voucher.update');
        Route::delete('/auftraege/{case}/gutschein', [VoucherController::class, 'destroy'])
            ->name('projects.voucher.destroy');
        Route::post('/auftraege/{case}/gutschein/eingeloest', [VoucherController::class, 'redeem'])
            ->name('projects.voucher.redeem');

        // E-06. The client is the only one who can start a thread (see
        // StartThread, reached from routes/portal.php) — this GET reads
        // whatever the client has already opened, and the POST beside it is
        // staff's reply on it, never an origination of its own.
        Route::get('/auftraege/{case}/nachrichten', [CaseController::class, 'messages'])
            ->name('projects.messages');
        Route::post('/auftraege/{case}/nachrichten', [ThreadController::class, 'reply'])
            ->name('threads.reply');
        // What the client said elsewhere, written in afterwards. Nothing is
        // sent, so it originates nothing either — see RecordMessage.
        Route::post('/auftraege/{case}/nachrichten/nachtrag', [ThreadController::class, 'record'])
            ->name('threads.record');
        // E-13: cancel one that has not gone out yet.
        Route::delete('/auftraege/{case}/nachrichten/{message}', [ThreadController::class, 'cancel'])
            ->name('threads.cancel');

        Route::get('/auftraege/{case}/angebote', [CaseController::class, 'quotes'])
            ->name('projects.quotes');

        // The sidebar's own Angebote entry, between Anfragen and Projekte:
        // every quote across every project, not one project's tab.
        Route::get('/angebote', [QuoteController::class, 'index'])->name('quotes.index');

        Route::post('/auftraege/{case}/angebote', [QuoteController::class, 'store'])
            ->name('quotes.store');
        Route::get('/angebote/{quote}/positionen/{quoteItem}/bild', [QuoteController::class, 'itemImage'])
            ->name('quotes.items.image');
        Route::post('/angebote/{quote}/schaufenster', [QuoteController::class, 'storeShowcase'])
            ->name('quotes.showcase.store');
        Route::get('/angebote/{quote}/schaufenster/{index}', [QuoteController::class, 'showcase'])
            ->whereNumber('index')->name('quotes.showcase');
        Route::delete('/angebote/{quote}/schaufenster/{index}', [QuoteController::class, 'destroyShowcase'])
            ->whereNumber('index')->name('quotes.showcase.destroy');
        Route::patch('/angebote/{quote}', [QuoteController::class, 'update'])->name('quotes.update');
        // AURIC-817
        Route::patch('/angebote/{quote}/gueltigkeit', [QuoteController::class, 'extendValidity'])
            ->name('quotes.extend-validity');
        Route::post('/angebote/berechnen', QuoteCalculationController::class)->name('quotes.calculate');
        Route::post('/angebote/{quote}/vorschau', [QuoteController::class, 'preview'])->name('quotes.preview');
        Route::get('/angebote/{quote}/vorschau', [QuoteController::class, 'previewSheet'])->name('quotes.preview.sheet');
        Route::get('/angebote/{quote}/senden', [QuoteController::class, 'compose'])->name('quotes.compose');
        Route::post('/angebote/{quote}/versenden', [QuoteController::class, 'send'])->name('quotes.send');
        Route::get('/angebote/{quote}/nachfassen', [QuoteController::class, 'followUpForm'])->name('quotes.follow-up.form');
        Route::post('/angebote/{quote}/nachfassen', [QuoteController::class, 'followUp'])->name('quotes.follow-up');
        Route::post('/angebote/{quote}/versendet', [QuoteController::class, 'markSent'])->name('quotes.mark-sent');
        Route::post('/angebote/{quote}/angenommen', [QuoteController::class, 'markAccepted'])->name('quotes.mark-accepted');
        Route::delete('/angebote/{quote}/angenommen', [QuoteController::class, 'revokeAccepted'])->name('quotes.revoke-accepted');
        Route::post('/angebote/{quote}/empfaenger-uebernehmen', [QuoteController::class, 'adoptRecipient'])
            ->name('quotes.adopt-recipient');
        Route::post('/angebote/{quote}/als-paket', [QuoteController::class, 'saveAsPackage'])->name('quotes.saveAsPackage');
        Route::post('/angebote/{quote}/positionen/als-paket', [QuoteController::class, 'saveItemAsPackage'])->name('quotes.saveItemAsPackage');
        Route::get('/angebote/{quote}/pdf', [QuoteController::class, 'download'])->name('quotes.download');
        Route::post('/angebote/letzte-aktion', [QuoteController::class, 'chooseLastAction'])->name('quotes.last-action');
        Route::post('/angebote/{quote}/duplizieren', [QuoteController::class, 'duplicate'])->name('quotes.duplicate');
        Route::delete('/angebote/{quote}', [QuoteController::class, 'destroy'])->name('quotes.destroy');
        Route::patch('/oeffnungen/{view}', [DocumentViewController::class, 'update'])->name('document-views.update');

        // E-02: a project's own questionnaires, seeded from a FormTemplate
        // or started blank, then personalised freely — see FormInstance's
        // own doc comment.
        Route::get('/auftraege/{case}/frageboegen', [CaseController::class, 'forms'])
            ->name('projects.forms');
        Route::get('/auftraege/{case}/rechnungen', [CaseController::class, 'invoices'])
            ->name('projects.invoices');
        Route::post('/auftraege/{case}/frageboegen', [FormInstanceController::class, 'store'])
            ->name('form-instances.store');
        Route::patch('/frageboegen/{formInstance}', [FormInstanceController::class, 'update'])
            ->name('form-instances.update');
        // P-03 (#222). Sharing is what makes a questionnaire fillable in the
        // portal; without it the client's screen 404s, same as an internal
        // checklist on the same table should.
        Route::post('/frageboegen/{formInstance}/freigeben', [FormInstanceController::class, 'share'])
            ->name('form-instances.share');
        Route::post('/frageboegen/{formInstance}/abschliessen', [FormInstanceController::class, 'close'])
            ->name('form-instances.close');
        // E-03: recording answers — kept apart from update(), which
        // wholesale-replaces the field set.
        Route::patch('/frageboegen/{formInstance}/antworten', [FormInstanceController::class, 'answer'])
            ->name('form-instances.answer');

        Route::post('/frageboegen-felder/{formInstanceField}/datei', [FormInstanceController::class, 'upload'])
            ->name('form-instance-fields.upload');
        Route::get('/fragebogen-dateien/{file}', [FormInstanceController::class, 'download'])
            ->name('form-instance-files.download');
        Route::delete('/fragebogen-dateien/{file}', [FormInstanceController::class, 'destroyFile'])
            ->name('form-instance-files.destroy');

        Route::get('/auftraege/{case}/vertrag', [ContractController::class, 'show'])
            ->name('projects.contract');
        Route::post('/auftraege/{case}/vertraege', [ContractController::class, 'store'])
            ->name('contracts.store');
        Route::get('/vertraege/{contract}/pdf', [ContractController::class, 'download'])
            ->name('contracts.download');
        // Eine Fassung wird gesichert, nicht überschrieben: der unterschriebene
        // Stand bleibt abrufbar, bis die neue versendet ist.
        Route::patch('/vertraege/{contract}', [ContractController::class, 'update'])
            ->name('contracts.update');
        Route::patch('/vertraege/{contract}/frist', [ContractController::class, 'deadline'])
            ->name('contracts.deadline');
        Route::get('/vertraege/{contract}/senden', [ContractController::class, 'compose'])
            ->name('contracts.compose');
        Route::post('/vertraege/{contract}/versenden', [ContractController::class, 'send'])
            ->name('contracts.send');
        Route::post('/vertraege/{contract}/unterzeichner', [ContractSignerController::class, 'store'])
            ->name('contract-signers.store');
        Route::delete('/unterzeichner/{signer}', [ContractSignerController::class, 'destroy'])
            ->name('contract-signers.destroy');
        Route::post('/unterzeichner/{signer}/erinnerung', [ContractSignerController::class, 'remind'])
            ->name('contract-signers.remind');

        // G-02: app-proxied multipart ingest into a gallery's quarantine
        // prefix. galleries.uploads.* is a JSON API for the browser's own
        // chunked uploader (resources/js/admin/lib/multipartUpload.ts), not
        // Inertia — see MultipartUploadController.
        // C-19 (#255): the gallery as a record with five tabs, not a data
        // sheet with switches. Uploading lives in the Bilder tab itself now
        // — no separate ingest screen.
        Route::get('/galerien', [GalleryIndexController::class, 'index'])->name('galleries.index');
        // /galerien/neu bleibt über /galerien/{gallery}, aus demselben Grund
        // wie /pakete/neu über /pakete/{package}.
        Route::get('/galerien/neu', [GalleryIndexController::class, 'create'])->name('galleries.create');
        Route::post('/galerien', [GalleryIndexController::class, 'store'])->name('galleries.store');
        // Die Anlege-Wizards der Übersicht: erst Projekt oder Anfrage, dann der
        // Editor, den das Projekt schon hat. Angelegt wird weiter am Projekt.
        Route::get('/shootings/neu', [ShootController::class, 'create'])->name('shoots.wizard');
        Route::get('/angebote/neu', [QuoteController::class, 'create'])->name('quotes.wizard');
        Route::get('/angebote/hochladen', [QuoteImportController::class, 'create'])->name('quotes.import.create');
        Route::post('/angebote/hochladen', [QuoteImportController::class, 'store'])->name('quotes.import.store');
        Route::get('/angebote/{quote}/bearbeiten', [QuoteImportController::class, 'edit'])->name('quotes.import.edit');
        Route::put('/angebote/{quote}/hochgeladen', [QuoteImportController::class, 'update'])->name('quotes.import.update');
        Route::delete('/angebote/{quote}/hochgeladen', [QuoteImportController::class, 'destroy'])->name('quotes.import.destroy');
        Route::post('/angebote/{quote}/datei', [QuoteImportController::class, 'file'])->name('quotes.import.file');
        Route::get('/frageboegen/neu', [FormInstanceController::class, 'create'])->name('form-instances.wizard');
        // /angebote/neu bleibt über /angebote/{quote}, aus demselben Grund
        // wie /galerien/neu über /galerien/{gallery}. The overview's row
        // target: this one quote, capsuled, not the project's whole
        // Angebote tab.
        Route::get('/angebote/{quote}', [QuoteController::class, 'show'])->name('quotes.show');
        // Bereich, Set und Einstellungsabschnitt stehen im Pfad, nicht in
        // einem ref(): sonst wirft jedes Neuladen den Menschen zurueck auf
        // Bilder/Alle und die Zurueck-Taste verlaesst die Galerie. Das
        // Projekt macht es seit jeher so (/auftraege/{case}/shootings).
        //
        // Reihenfolge zaehlt: die beiden spezielleren Pfade stehen ueber
        // /{bereich?}, sonst schluckt dessen Platzhalter "bilder" und der
        // Rest des Pfades faellt weg.
        //
        // ->missing() statt einer eigenen Pruefung: ein Lesezeichen auf ein
        // zusammengelegtes Set soll im Bereich landen, nicht aus der Galerie
        // werfen. Die Bindung selbst bleibt damit die einzige Stelle, die
        // Sets aufloest.
        Route::get('/galerien/{gallery}/bilder/{set}', [GalleryRecordController::class, 'set'])
            ->scopeBindings()
            // Der Elternteil ist an dieser Stelle schon gebunden — fehlt er,
            // steht hier kein Modell und 404 ist die richtige Antwort.
            ->missing(fn (Request $request) => $request->route('gallery') instanceof Gallery
                ? redirect()->route('galleries.show', [$request->route('gallery'), 'bilder'])
                : abort(404))
            ->name('galleries.show.set');
        Route::get('/galerien/{gallery}/einstellungen/{abschnitt}', [GalleryRecordController::class, 'section'])
            ->name('galleries.show.section');
        Route::get('/galerien/{gallery}/{bereich?}', [GalleryRecordController::class, 'show'])
            ->whereIn('bereich', ['bilder', 'auswahl', 'gestaltung', 'einstellungen', 'aktivitaet'])
            ->name('galleries.show');
        Route::patch('/galerien/{gallery}', [GalleryRecordController::class, 'update'])
            ->name('galleries.update');
        // AURIC-819: Laufzeit direkt aus der Liste oder den Einstellungen verlängern.
        Route::post('/galerien/{gallery}/verlaengern', [GalleryRecordController::class, 'extendExpiry'])
            ->name('galleries.extend-expiry');
        Route::get('/galerien/{gallery}/ausgeblendet', [AssetHideController::class, 'index'])
            ->name('galleries.hidden.index');
        Route::delete('/galerien/{gallery}/ausgeblendet/{hide}', [AssetHideController::class, 'restore'])
            ->name('galleries.hidden.restore');
        Route::post('/galerien/{gallery}/kommentare/{comment}/antwort', [AssetCommentReplyController::class, 'store'])
            ->name('galleries.comments.reply');
        Route::post('/galerien/{gallery}/favoriten-aufgabe', [GalleryFavoritesTaskController::class, 'store'])
            ->name('galleries.favorites-task');
        Route::post('/galerien/{gallery}/listen/{list}/uebernehmen', [GalleryListAcceptController::class, 'store'])
            ->name('galleries.lists.accept');
        Route::post('/galerien/{gallery}/listen/{list}/freigeben', [GalleryListReopenController::class, 'store'])
            ->name('galleries.lists.reopen');
        Route::get('/galerien/{gallery}/listen/{list}/dateinamen.txt', [GalleryListExportController::class, 'filenames'])
            ->name('galleries.lists.filenames');
        Route::post('/galerien/{gallery}/listen/{list}/download', [GalleryListExportController::class, 'download'])
            ->name('galleries.lists.download');
        Route::get('/galerien/{gallery}/listen/{list}/download/{zipBuildPart}', [GalleryListExportController::class, 'part'])
            ->name('galleries.lists.download.part');
        Route::post('/galerien/{gallery}/duplizieren', [GalleryRecordController::class, 'duplicate'])
            ->name('galleries.duplicate');
        Route::post('/galerien/{gallery}/kopie-fortsetzen', [GalleryRecordController::class, 'resumeCopy'])
            ->name('galleries.copy.resume');
        Route::delete('/galerien/{gallery}', [GalleryRecordController::class, 'destroy'])
            ->name('galleries.destroy');
        Route::post('/galerien/{gallery}/vorlage', [GalleryPresetController::class, 'storeFromGallery'])
            ->name('galleries.preset.store');
        Route::post('/galerien/{gallery}/vorlage-anwenden', [GalleryPresetController::class, 'applyToGallery'])
            ->name('galleries.preset.apply');
        // R31: JSON, not Inertia — the head button opens the returned url in
        // a new tab, the More menu item copies it, neither wants a page
        // reload out of this call.
        Route::post('/galerien/{gallery}/vorschau', [GalleryPreviewController::class, 'button'])
            ->name('galleries.preview.button');
        Route::post('/galerien/{gallery}/vorschau-link', [GalleryPreviewController::class, 'link'])
            ->name('galleries.preview.link');
        Route::post('/galerien/{gallery}/sets', [GallerySetController::class, 'store'])
            ->name('galleries.sets.store');
        // Above /sets/{set}, sonst schluckt die Bindung "reihenfolge"
        // als public_id.
        Route::patch('/galerien/{gallery}/sets/reihenfolge', [GallerySetController::class, 'reorder'])
            ->name('galleries.sets.reorder');
        Route::patch('/galerien/{gallery}/sets/{set}', [GallerySetController::class, 'update'])
            ->scopeBindings()
            ->name('galleries.sets.update');
        Route::patch('/galerien/{gallery}/sets/{set}/dichte', [GallerySetController::class, 'density'])
            ->scopeBindings()
            ->name('galleries.sets.density');
        Route::delete('/galerien/{gallery}/sets/{set}', [GallerySetController::class, 'destroy'])
            ->scopeBindings()
            ->name('galleries.sets.destroy');
        Route::post('/galerien/{gallery}/uploads', [MultipartUploadController::class, 'store'])
            ->name('galleries.uploads.store');
        Route::put('/uploads/{multipartUpload}/teile/{partNumber}', [MultipartUploadController::class, 'uploadPart'])
            ->whereNumber('partNumber')
            ->name('galleries.uploads.parts.store');
        Route::post('/uploads/{multipartUpload}/abschluss', [MultipartUploadController::class, 'complete'])
            ->name('galleries.uploads.complete');
        Route::delete('/uploads/{multipartUpload}', [MultipartUploadController::class, 'destroy'])
            ->name('galleries.uploads.destroy');

        // G-12: the studio side of proofing — every favorited asset in the
        // gallery's current version, as a Lightroom-importable filename
        // list. No admin gallery-detail screen exists yet to hang a button
        // on (see the controller's own doc comment), so this is reachable by
        // URL only until one does.
        Route::get('/galerien/{gallery}/lightroom-export', GalleryLightroomExportController::class)
            ->name('galleries.lightroom-export');

        // G-04: the ingest screen's "needs attention" tray — re-runs G-03's
        // ingest pipeline for one Failed asset. Inertia (a redirect back),
        // not the JSON API above: this reloads the same ingest screen's
        // props rather than driving client-side upload state.
        Route::post('/medien/{asset}/wiederholen', [FailedAssetController::class, 'retry'])
            ->name('assets.retry');

        Route::post('/galerien/{gallery}/bilder/verschieben', [GalleryAssetController::class, 'move'])
            ->name('galleries.assets.move');
        Route::delete('/galerien/{gallery}/bilder', [GalleryAssetController::class, 'remove'])
            ->name('galleries.assets.remove');
        Route::get('/galerien/{gallery}/bilder/{asset}/original', [GalleryAssetController::class, 'original'])
            ->scopeBindings()
            ->name('galleries.assets.original');
        Route::get('/galerien/{gallery}/bilder/{asset}/vorschau', [GalleryAssetController::class, 'preview'])
            ->scopeBindings()
            ->name('galleries.assets.preview');
        Route::patch('/galerien/{gallery}/titelbild', [GalleryAssetController::class, 'cover'])
            ->name('galleries.cover');

        Route::post('/galerien/{gallery}/uploads/pruefen', UploadPrecheckController::class)
            ->name('galleries.uploads.precheck');

        Route::post('/galerien/{gallery}/veroeffentlichen', [GalleryPublicationController::class, 'store'])
            ->name('galleries.publish');
        Route::delete('/galerien/{gallery}/veroeffentlichung', [GalleryPublicationController::class, 'destroy'])
            ->name('galleries.withdraw');

        // R32/R39: More menu's "Pre-release" — shares the address before
        // anything is published.
        Route::post('/galerien/{gallery}/pre-release', [GalleryPrereleaseController::class, 'store'])
            ->name('galleries.prerelease.start');
        Route::delete('/galerien/{gallery}/pre-release', [GalleryPrereleaseController::class, 'destroy'])
            ->name('galleries.prerelease.stop');

        // No GET here: the Zahlungen card lives on the project overview
        // itself (CaseController::show), not a tab of its own — see the
        // note in CaseHeaderData::fromCase.
        Route::post('/auftraege/{case}/zahlungsplan', [PaymentPlanController::class, 'store'])
            ->name('payment-plans.store');
        Route::post('/auftraege/{case}/zahlungsplan/aus-angebot', [PaymentPlanController::class, 'fromQuote'])
            ->name('payment-plans.from-quote');
        Route::post('/auftraege/{case}/angebote/{quote}/raten', [PaymentPlanController::class, 'addRates'])
            ->name('payment-plans.add-rates');
        Route::post('/auftraege/{case}/angebote/{quote}/raten-erledigen', [PaymentPlanController::class, 'waiveRemaining'])
            ->name('payment-plans.waive-remaining');
        Route::post('/auftraege/{case}/angebote/{quote}/nicht-noetig', [PaymentPlanController::class, 'waive'])
            ->name('payment-plans.waive');
        Route::post('/auftraege/{case}/zahlungen/nicht-noetig', [PaymentPlanController::class, 'waive'])
            ->name('payment-plans.waive-all');
        Route::patch('/zahlungsplaene/{paymentPlan}', [PaymentPlanController::class, 'update'])
            ->name('payment-plans.update');

        // #418: one call closes the plan. See SettlePaymentPlan.
        Route::post('/zahlungsplaene/{paymentPlan}/abwickeln', [PaymentPlanController::class, 'settle'])
            ->name('payment-plans.settle');

        // T-07's staff action: date, method and reference, recorded once —
        // never a status flipped on its own. See MarkInstallmentPaid.
        Route::post('/raten/{installment}/bezahlt', [PaymentInstallmentController::class, 'markPaid'])
            ->name('payment-installments.mark-paid');
        Route::delete('/raten/{installment}/bezahlt', [PaymentInstallmentController::class, 'undoPaid'])
            ->name('payment-installments.undo-paid');
        Route::patch('/raten/{installment}/eingang', [PaymentInstallmentController::class, 'dateTick'])
            ->name('payment-installments.date-tick');
        Route::patch('/raten/{installment}/erinnerung-automatik', [PaymentInstallmentController::class, 'toggleReminderAutomation'])
            ->name('payment-installments.reminder-automation');

        // M-06's "Fällig stellen" for one rate on its own invoice.
        Route::post('/raten/{installment}/rechnung', [PaymentInstallmentController::class, 'issueInvoice'])
            ->name('payment-installments.issue-invoice');
        Route::patch('/raten/{installment}/angebot', [PaymentInstallmentController::class, 'assignQuote'])
            ->name('payment-installments.assign-quote');

        // #480: the invoice as a document of its own. /rechnungen/neu stays
        // above /rechnungen/{invoice}.
        Route::get('/rechnungen', [InvoiceController::class, 'index'])->name('invoices.index');
        Route::get('/rechnungen/neu', [InvoiceController::class, 'create'])->name('invoices.create');
        Route::post('/rechnungen', [InvoiceController::class, 'store'])->name('invoices.store');
        Route::post('/rechnungen/vorschau', [InvoiceController::class, 'preview'])->name('invoices.preview');
        Route::post('/rechnungen/entwuerfe', [InvoiceController::class, 'storeDraft'])->name('invoice-drafts.store');
        Route::get('/rechnungen/entwuerfe/{draft}', [InvoiceController::class, 'showDraft'])
            ->missing(fn (Request $request) => ($invoice = cache("invoice-draft-issued:{$request->route('draft')}"))
                ? redirect("/rechnungen/{$invoice}/versenden")
                : abort(404))
            ->name('invoice-drafts.show');
        Route::put('/rechnungen/entwuerfe/{draft}', [InvoiceController::class, 'updateDraft'])->name('invoice-drafts.update');
        Route::delete('/rechnungen/entwuerfe/{draft}', [InvoiceController::class, 'destroyDraft'])->name('invoice-drafts.destroy');
        Route::get('/rechnungen/hochladen', [InvoiceImportController::class, 'create'])->name('invoices.import.create');
        Route::post('/rechnungen/hochladen', [InvoiceImportController::class, 'store'])->name('invoices.import.store');
        Route::get('/rechnungen/{invoice}/bearbeiten', [InvoiceImportController::class, 'edit'])->name('invoices.import.edit');
        Route::put('/rechnungen/{invoice}/hochgeladen', [InvoiceImportController::class, 'update'])->name('invoices.import.update');
        Route::delete('/rechnungen/{invoice}/hochgeladen', [InvoiceImportController::class, 'destroy'])->name('invoices.import.destroy');
        Route::post('/rechnungen/{invoice}/datei', [InvoiceImportController::class, 'file'])->name('invoices.import.file');
        Route::get('/rechnungen/{invoice}/datei', [InvoiceImportController::class, 'previewPages'])->name('invoices.import.preview');
        Route::get('/rechnungen/{invoice}/datei/{page}', [InvoiceImportController::class, 'previewPage'])
            ->whereNumber('page')->name('invoices.import.preview.page');
        Route::get('/rechnungen/{invoice}', [InvoiceController::class, 'show'])->name('invoices.show');
        Route::get('/rechnungen/{invoice}/pdf', [InvoiceController::class, 'download'])->name('invoices.download');
        Route::get('/rechnungen/{invoice}/vorschau', [InvoiceController::class, 'previewSheet'])->name('invoices.preview.sheet');

        // #415: the compose screen and the send. Issuing redirects into the
        // first; nothing sends on its own.
        Route::get('/rechnungen/{invoice}/versenden', [InvoiceController::class, 'sendView'])->name('invoices.send-view');
        Route::post('/rechnungen/{invoice}/versenden', [InvoiceController::class, 'send'])->name('invoices.send');
        Route::get('/rechnungen/{invoice}/erinnerung', [InvoiceController::class, 'reminderPreview'])->name('invoices.reminder.preview');
        Route::post('/rechnungen/{invoice}/erinnern', [InvoiceController::class, 'sendReminder'])->name('invoices.reminder.send');
        Route::post('/rechnungen/{invoice}/telefon-aufgabe', [InvoiceController::class, 'createCallTask'])->name('invoices.call-task');
        Route::post('/rechnungen/{invoice}/zahlung', [InvoiceController::class, 'recordPayment'])->name('invoices.record-payment');
        Route::delete('/rechnungen/{invoice}/zahlung', [InvoiceController::class, 'undoPayment'])->name('invoices.undo-payment');

        // #408: the only way back out of an issued invoice. #409: what money
        // already received gets instead.
        Route::post('/rechnungen/{invoice}/storno', [InvoiceController::class, 'cancel'])->name('invoices.cancel');
        Route::post('/rechnungen/{invoice}/gutschrift', [InvoiceController::class, 'creditNote'])->name('invoices.credit-note');
        Route::post('/rechnungen/{invoice}/abweichung', [InvoiceController::class, 'confirmDeviation'])->name('invoices.confirm-deviation');
        Route::put('/rechnungen/{invoice}/gutschrift/entwurf', [InvoiceController::class, 'saveCreditNoteDraft'])->name('invoices.credit-note-draft.save');
        Route::delete('/rechnungen/{invoice}/gutschrift/entwurf', [InvoiceController::class, 'destroyCreditNoteDraft'])->name('invoices.credit-note-draft.destroy');
        Route::post('/rechnungen/{invoice}/gutschrift/vorschau', [InvoiceController::class, 'creditNotePreview'])->name('invoices.credit-note.preview');
        Route::post('/rechnungen/{invoice}/gutschrift/berechnen', [InvoiceController::class, 'creditNoteState'])->name('invoices.credit-note.state');
        Route::post('/rechnungen/{invoice}/gutschrift/hochladen', [CreditNoteImportController::class, 'store'])->name('invoices.credit-note.import.store');
        Route::put('/rechnungen/{invoice}/gutschrift/{creditNote}/hochgeladen', [CreditNoteImportController::class, 'update'])->name('invoices.credit-note.import.update');
        Route::delete('/rechnungen/{invoice}/gutschrift/{creditNote}/hochgeladen', [CreditNoteImportController::class, 'destroy'])->name('invoices.credit-note.import.destroy');
        Route::post('/rechnungen/{invoice}/gutschrift/{creditNote}/datei', [CreditNoteImportController::class, 'file'])->name('invoices.credit-note.import.file');

        Route::redirect('/gutschriften', '/rechnungen?filter=credits');

        Route::get('/vertraege', ContractIndexController::class)->name('contracts.index');
        Route::get('/rechnungen/{invoice}/gutschrift/neu', [InvoiceController::class, 'creditNoteForm'])->name('invoices.credit-note-form');
        Route::get('/rechnungen/{invoice}/gutschrift/{creditNote}', [InvoiceController::class, 'downloadCreditNote'])
            ->name('invoices.credit-note.download');

        Route::post('/auftraege/{case}/shootings', [ShootController::class, 'store'])
            ->name('shoots.store');
        Route::delete('/shootings/{shoot}', [ShootController::class, 'destroy'])
            ->name('shoots.destroy');
        Route::post('/shootings/{shoot}/status', [ShootController::class, 'advance'])
            ->name('shoots.advance');
        Route::post('/shootings/{shoot}/absage', [ShootController::class, 'cancel'])
            ->name('shoots.cancel');
        Route::post('/shootings/{shoot}/absage-zuruecknehmen', [ShootController::class, 'uncancel'])
            ->name('shoots.uncancel');
        Route::post('/shootings/{shoot}/haupttermin', [ShootController::class, 'designatePrimary'])
            ->name('shoots.primary');

        Route::post('/shootings/{shoot}/crew', [CrewController::class, 'store'])->name('crew.store');
        Route::delete('/crew/{assignment}', [CrewController::class, 'destroy'])->name('crew.destroy');

        // E-04: the day-of schedule, shoot-scoped for the same reason the
        // wedding-day timeline is not the engagement session's. Export routes
        // sit beside the CRUD rather than under a separate controller — both
        // read the same `timeline` relation, just rendered differently.
        Route::post('/shootings/{shoot}/ablauf', [TimelineController::class, 'store'])
            ->name('timeline.store');
        Route::patch('/ablauf/{entry}', [TimelineController::class, 'update'])
            ->name('timeline.update');
        Route::delete('/ablauf/{entry}', [TimelineController::class, 'destroy'])
            ->name('timeline.destroy');
        Route::get('/shootings/{shoot}/ablauf.pdf', [TimelineController::class, 'pdf'])
            ->name('timeline.pdf');
        Route::get('/shootings/{shoot}/ablauf.ics', [TimelineController::class, 'ics'])
            ->name('timeline.ics');

        Route::post('/shootings/{shoot}/checkliste', [ShotListItemController::class, 'store'])
            ->name('shot-list-items.store');
        Route::post('/checkliste/{item}/erledigt', [ShotListItemController::class, 'toggle'])
            ->name('shot-list-items.toggle');
        Route::delete('/checkliste/{item}', [ShotListItemController::class, 'destroy'])
            ->name('shot-list-items.destroy');

        // T-24: die Aufgabenflaeche des Studios. /auftraege/{case}/aufgaben
        // beantwortet "was ist an diesem Auftrag offen", diese hier "was ist
        // an mir offen" — die Frage, die eine Zuweisung ueberhaupt erst stellt.
        Route::get('/aufgaben', TaskBoardController::class)->name('tasks.index');

        Route::post('/aufgaben', [TaskController::class, 'storeStudio'])->name('tasks.store-studio');
        Route::post('/auftraege/{case}/aufgaben', [TaskController::class, 'store'])
            ->name('tasks.store');
        Route::post('/aufgaben/{task}/erledigt', [TaskController::class, 'complete'])
            ->name('tasks.complete');
        Route::post('/aufgaben/{task}/wieder-oeffnen', [TaskController::class, 'reopen'])
            ->name('tasks.reopen');
        // S-12: what this task waits on. Its own route rather than a field on
        // completion, because changing a dependency and finishing the work
        // are different decisions taken at different moments.
        Route::post('/aufgaben/{task}/abhaengigkeit', [TaskController::class, 'depend'])
            ->name('tasks.depend');
        // T-24: Zuständigkeit. Eigene Route aus demselben Grund wie oben —
        // wer etwas übernimmt, erledigt es nicht im selben Zug.
        Route::post('/aufgaben/{task}/zustaendig', [TaskController::class, 'assign'])
            ->name('tasks.assign');
        Route::patch('/aufgaben/{task}', [TaskController::class, 'update'])->name('tasks.update');
        Route::delete('/aufgaben/{task}', [TaskController::class, 'destroy'])->name('tasks.destroy');

        Route::post('/auftraege/{case}/notizen', [InternalNoteController::class, 'store'])
            ->name('notes.store');
        Route::patch('/notizen/{note}', [InternalNoteController::class, 'update'])->name('notes.update');
        Route::delete('/notizen/{note}', [InternalNoteController::class, 'destroy'])
            ->name('notes.destroy');
    });
});
