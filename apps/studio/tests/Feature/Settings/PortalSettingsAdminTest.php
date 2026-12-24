<?php

use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// staffMember(), routesForSurface() live in tests/Pest.php — see the note there.

beforeEach(fn () => Cache::store('redis')->flush());

it('hands every portal setting to the settings screen, every capability switch off by default', function () {
    $props = $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get('/einstellungen/portal')
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['settings'])
        ->toHaveKey('maintenanceEnabled', false)
        ->toHaveKey('acceptQuotesEnabled', false)
        ->toHaveKey('paymentStatusEnabled', false)
        ->toHaveKey('messagingMode', 'off');
});

it('saves how long the invoice link opens without a sign-in', function () {
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch('/einstellungen/portal', ['portal_invoice_link_days' => 14])
        ->assertRedirect();

    expect(StudioSettings::query()->sole()->portal_invoice_link_days)->toBe(14);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch('/einstellungen/portal', ['portal_invoice_link_days' => 0])
        ->assertSessionHasErrors('portal_invoice_link_days');
});

it('updates the maintenance switch, its message and the welcome text, and audits the owner', function () {
    $owner = staffMember(StaffRole::Admin);

    $this->actingAs($owner, 'staff')
        ->patch('/einstellungen/portal', [
            'portal_maintenance_enabled' => true,
            'portal_maintenance_message' => 'Das Portal ist gerade nicht erreichbar.',
            'portal_welcome_active' => 'Schön, dass Sie da sind.',
            'portal_accept_quotes_enabled' => false,
            'portal_payment_status_enabled' => true,
            'portal_messaging_mode' => 'booking',
        ])
        ->assertRedirect();

    $row = StudioSettings::query()->sole();

    expect($row->portal_maintenance_enabled)->toBeTrue()
        ->and($row->portal_maintenance_message)->toBe('Das Portal ist gerade nicht erreichbar.')
        ->and($row->portal_welcome_active)->toBe('Schön, dass Sie da sind.')
        ->and($row->portal_payment_status_enabled)->toBeTrue()
        ->and($row->portal_accept_quotes_enabled)->toBeFalse()
        ->and($row->portal_messaging_mode)->toBe('booking')
        ->and(AuditLog::where('event', 'studio_settings.updated')
            ->where('context->key', 'portal_maintenance_enabled')->sole()->actor_id)->toBe($owner->id);
});

// Die Vorschau neben dem Formular ist die Portal-Startseite selbst. Sie
// zeigt den Text des Zustands, den der Umschalter nennt.
it('renders the portal home preview with the greeting of the asked state', function () {
    StudioSettings::query()->update([
        'portal_welcome_inquiry' => 'Wir haben eure Anfrage.',
        'portal_welcome_done' => 'Eure Bilder liegen weiter hier.',
    ]);

    $props = $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get('/einstellungen/portal/vorschau?zustand=done')
        ->viewData('page')['props'];

    expect($props['welcomeText'])->toBe('Eure Bilder liegen weiter hier.')
        ->and($props['portalBranding'])->toHaveKey('displayName')
        ->and($props['portalLegal'])->toHaveKey('impressumUrl');
});

// Getippt schlägt gespeichert, sonst stünde die Vorschau still, bis jemand
// speichert.
it('prefers the typed greeting over the saved one', function () {
    StudioSettings::query()->update(['portal_welcome_inquiry' => 'Wir haben eure Anfrage.']);

    expect($this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get('/einstellungen/portal/vorschau?zustand=inquiry&text=Noch+nicht+gespeichert')
        ->viewData('page')['props']['welcomeText'])->toBe('Noch nicht gespeichert');
});

it('hands the four legal texts and their templates to the Impressum & AGB screen', function () {
    $props = $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get('/einstellungen/impressum-agb')
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['settings'])
        ->toHaveKeys(['impressumUrl', 'datenschutzUrl', 'agbUrl', 'widerrufUrl', 'legalFamilies'])
        ->toHaveKey('agbAttach', false)
        ->toHaveKey('widerrufAttach', false)
        ->and($props)->toHaveKey('legalTemplates');
});

it('rejects a Datenschutz link that is not a URL', function () {
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch('/einstellungen/impressum-agb', [
            'portal_legal_datenschutz_url' => 'not-a-url',
        ])
        ->assertInvalid(['portal_legal_datenschutz_url']);
});

it('stores the legal links and the attach switches on the Impressum & AGB route', function () {
    $owner = staffMember(StaffRole::Admin);

    $this->actingAs($owner, 'staff')
        ->patch('/einstellungen/impressum-agb', [
            'portal_legal_datenschutz_url' => 'https://atelier-nordlicht.de/datenschutz',
            'portal_legal_agb_url' => 'https://atelier-nordlicht.de/agb',
            'portal_legal_agb_attach' => true,
        ])
        ->assertRedirect();

    $row = StudioSettings::query()->sole();

    expect($row->portal_legal_datenschutz_url)->toBe('https://atelier-nordlicht.de/datenschutz')
        ->and($row->portal_legal_agb_url)->toBe('https://atelier-nordlicht.de/agb')
        ->and($row->portal_legal_agb_attach)->toBeTrue()
        ->and($row->portal_legal_widerruf_attach)->toBeFalse();
});

it('gives every non-owner role the same response on the portal settings route as a route that does not exist', function (StaffRole $role, int $status) {
    $missing = $this->actingAs(staffMember($role), 'staff')->get('/this-route-does-not-exist-xyz');

    $response = $this->actingAs(staffMember($role), 'staff')->get('/einstellungen/portal');

    $response->assertStatus($status);

    if ($status === 404) {
        expect($response->status())->toBe($missing->status());
    }
})->with([
    [StaffRole::Admin, 200],
    [StaffRole::Manager, 404],
    [StaffRole::Contributor, 404],
    [StaffRole::Contributor, 404],
    [StaffRole::Contributor, 404],
]);

it('declares an audience on the portal settings route, same as every other admin route', function () {
    $routes = routesForSurface('admin');

    $route = collect($routes)->firstWhere(fn ($route) => $route->uri() === 'einstellungen/portal');

    expect($route)->not->toBeNull()
        ->and(collect($route->gatherMiddleware())->contains(fn ($m) => str_starts_with((string) $m, 'audience:')))->toBeTrue();
});

it('leaves the settings a pane does not show untouched', function () {
    $owner = staffMember(StaffRole::Admin);

    $this->actingAs($owner, 'staff')
        ->patch('/einstellungen/portal', [
            'portal_maintenance_enabled' => true,
            'portal_accept_quotes_enabled' => true,
            'portal_payment_status_enabled' => false,
            'portal_messaging_mode' => 'any',
        ])
        ->assertRedirect();

    $this->actingAs($owner, 'staff')
        ->patch('/einstellungen/impressum-agb', [
            'portal_legal_datenschutz_url' => 'https://atelier-nordlicht.de/datenschutz',
        ])
        ->assertRedirect();

    $row = StudioSettings::query()->sole();

    expect($row->portal_legal_datenschutz_url)->toBe('https://atelier-nordlicht.de/datenschutz')
        ->and($row->portal_maintenance_enabled)->toBeTrue()
        ->and($row->portal_messaging_mode)->toBe('any')
        ->and($row->portal_accept_quotes_enabled)->toBeTrue();
});

// Der Kontakt ist eine Person und steht deshalb auf einem eigenen Bildschirm:
// Name und Bild waren vorher nirgends zu hinterlegen.
it('stores the portal contact person, its picture and serves the picture on both surfaces', function () {
    Storage::fake('documents');
    $owner = staffMember(StaffRole::Admin);

    $this->actingAs($owner, 'staff')
        ->patch('/einstellungen/portal/kontakt', [
            'portal_contact_name' => 'Jana Wolf',
            'portal_contact_phone' => '+49 40 4321987',
            'portal_contact_email' => 'jana@atelier-nordlicht.de',
            'portal_contact_response_time' => 'Antwort binnen 24 Stunden',
            'portal_contact_avatar' => UploadedFile::fake()->image('kontakt.png'),
        ])
        ->assertSessionHasNoErrors();

    $row = StudioSettings::query()->sole();

    expect($row->portal_contact_name)->toBe('Jana Wolf')
        ->and($row->portal_contact_response_time)->toBe('Antwort binnen 24 Stunden')
        ->and($row->portal_contact_avatar_path)->not->toBeNull();

    Storage::disk('documents')->assertExists($row->portal_contact_avatar_path);

    expect(AuditLog::where('event', 'studio_settings.updated')
        ->where('context->key', 'portal_contact_avatar_path')->sole()->actor_id)->toBe($owner->id);

    $props = $this->get('/einstellungen/portal/kontakt')->assertOk()->viewData('page')['props'];

    expect($props['settings']['contactName'])->toBe('Jana Wolf');

    $this->get($props['settings']['contactAvatarUrl'])->assertOk();
});

it('removes the contact picture and the file behind it', function () {
    Storage::fake('documents');
    $owner = staffMember(StaffRole::Admin);

    $this->actingAs($owner, 'staff')
        ->patch('/einstellungen/portal/kontakt', [
            'portal_contact_avatar' => UploadedFile::fake()->image('kontakt.png'),
        ])
        ->assertSessionHasNoErrors();

    $path = StudioSettings::query()->sole()->portal_contact_avatar_path;

    $this->actingAs($owner, 'staff')
        ->delete('/einstellungen/portal/kontakt/bild')
        ->assertRedirect();

    expect(StudioSettings::query()->sole()->portal_contact_avatar_path)->toBeNull();
    Storage::disk('documents')->assertMissing($path);
});

// Aus einer Kamera kommen acht Megapixel für einen Kreis von 54. Was ankommt,
// ist nicht, was liegen bleibt.
it('shrinks the uploaded contact picture to the width the card needs', function () {
    Storage::fake('documents');

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch('/einstellungen/portal/kontakt', [
            'portal_contact_avatar' => UploadedFile::fake()->image('kontakt.jpg', 2400, 1600),
        ])
        ->assertSessionHasNoErrors();

    $path = StudioSettings::query()->sole()->portal_contact_avatar_path;
    $stored = imagecreatefromstring(Storage::disk('documents')->get($path));

    expect($path)->toEndWith('.webp')
        ->and(imagesx($stored))->toBe(320)
        ->and(imagesy($stored))->toBe(213);
});

// Der Browser zeigte seine eigene Sprechblase und das Formular kam nie beim
// Server an; jetzt steht der Fehler unter dem Feld.
it('rejects a contact address that is not one, and a number that is not digits', function () {
    $owner = staffMember(StaffRole::Admin);

    $this->actingAs($owner, 'staff')
        ->patch('/einstellungen/portal/kontakt', [
            'portal_contact_email' => 'hi@czepter,de',
            'portal_contact_phone' => '017678697329as dasd',
        ])
        ->assertSessionHasErrors(['portal_contact_email', 'portal_contact_phone']);

    $this->actingAs($owner, 'staff')
        ->patch('/einstellungen/portal/kontakt', [
            'portal_contact_email' => 'hi@czepter.de',
            'portal_contact_phone' => '+49 176 78697329',
        ])
        ->assertSessionHasNoErrors();
});

it('shows the offer shelf in the preview only while the switch is on', function () {
    $owner = staffMember(StaffRole::Admin);

    $on = $this->actingAs($owner, 'staff')->get('/einstellungen/portal/vorschau?leistungen=1')->viewData('page')['props']['shelf'];
    $off = $this->actingAs($owner, 'staff')->get('/einstellungen/portal/vorschau?leistungen=0')->viewData('page')['props']['shelf'];

    expect($on)->not->toBeEmpty()->and($off)->toBe([]);
});

it('rejects a contact phone that is not a phone number', function () {
    $owner = staffMember(StaffRole::Admin);

    $this->actingAs($owner, 'staff')
        ->patch('/einstellungen/portal/kontakt', ['portal_contact_phone' => 'sadsdfdfs sdfsdfsd'])
        ->assertSessionHasErrors('portal_contact_phone');

    $this->actingAs($owner, 'staff')
        ->patch('/einstellungen/portal/kontakt', ['portal_contact_phone' => '+49 40 123456-7'])
        ->assertSessionHasNoErrors();
});

it('draws the preview with the brand as typed, and ignores what is not a colour or a local blob', function () {
    $owner = staffMember(StaffRole::Admin);

    $typed = $this->actingAs($owner, 'staff')
        ->get('/einstellungen/portal/vorschau?name=Atelier+Neu&akzent=%23112233&schrift=cormorant&logo=blob:http://x/1&adresse=Hafen+1')
        ->viewData('page')['props'];

    expect($typed['portalBranding'])->toMatchArray(['displayName' => 'Atelier Neu', 'accentColor' => '#112233', 'logoUrl' => 'blob:http://x/1', 'address' => 'Hafen 1'])
        ->and($typed['fontPair'])->toBe('cormorant');

    $refused = $this->actingAs($owner, 'staff')
        ->get('/einstellungen/portal/vorschau?akzent=red&logo=https://evil.example/p.gif&schrift=nope')
        ->viewData('page')['props'];

    expect($refused['portalBranding']['accentColor'])->not->toBe('red')
        ->and($refused['portalBranding']['logoUrl'])->not->toBe('https://evil.example/p.gif')
        ->and($refused['fontPair'])->not->toBe('nope');
});
