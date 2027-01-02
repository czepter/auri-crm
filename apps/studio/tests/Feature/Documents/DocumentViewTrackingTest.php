<?php

use App\Crm\Actions\IssueClientDeepLink;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Enums\FormFieldType;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Contact;
use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use App\Crm\Screens\ReadStudioActivity;
use App\Documents\Models\DocumentView;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Payments\Models\Invoice;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\Surface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

function projectWithAllDocuments(): array
{
    Storage::fake('documents');
    Cache::store('redis')->flush();
    StudioSettings::query()->update(['portal_payment_status_enabled' => true]);

    $project = ClientCase::factory()->create(['portal_visible' => true]);
    markBooked($project);
    $contact = Contact::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);

    $quote = Quote::factory()->for($project, 'case')->create([
        'status' => QuoteStatus::Sent,
        'number' => 'AN-2026-10',
        'sent_at' => now()->subDays(2),
        'valid_until' => today()->addDays(10),
    ]);
    $contract = renderedContract($project);
    $form = FormInstance::factory()->for($project, 'case')->create([
        'name' => 'Ablauf',
        'shared_at' => now()->subDay(),
    ]);
    FormInstanceField::factory()->for($form)->create([
        'label' => 'Wunschzeit',
        'type' => FormFieldType::ShortText,
        'sort_order' => 0,
    ]);
    $invoice = Invoice::create([
        'case_id' => $project->id,
        'contact_id' => $contact->id,
        'number' => 'RE-2026-10',
        'issued_at' => now()->subDay(),
    ]);

    return [$project, $contact, $quote, $contract, $form, $invoice];
}

it('enforces exactly one document foreign key on document_views via CHECK constraint', function () {
    [$project, , $quote, $contract, $form, $invoice] = projectWithAllDocuments();

    $insert = fn (array $fks) => DB::table('document_views')->insert([
        'tenant_id' => config('tenancy.tenant_id'),
        'public_id' => (string) new Cuid2,
        'via' => 'portal',
        'counts' => true,
        'viewed_at' => now(),
        ...$fks,
    ]);

    $insert(['quote_id' => $quote->id]);
    $insert(['invoice_id' => $invoice->id]);
    $insert(['contract_id' => $contract->id]);
    $insert(['form_instance_id' => $form->id]);

    expect(DocumentView::count())->toBe(4);

    expect(fn () => $insert([]))->toThrow(QueryException::class);
    expect(fn () => $insert(['quote_id' => $quote->id, 'contract_id' => $contract->id]))->toThrow(QueryException::class);
    expect(fn () => $insert(['contract_id' => $contract->id, 'form_instance_id' => $form->id]))->toThrow(QueryException::class);
    expect(fn () => $insert(['invoice_id' => $invoice->id, 'form_instance_id' => $form->id]))->toThrow(QueryException::class);
});

it('records counting views for contract and questionnaire across portal, share link and deep link and exposes them to studio screens', function () {
    [$project, $contact, $quote, $contract, $form, $invoice] = projectWithAllDocuments();

    app(IssueClientDeepLink::class)($contact, $project, DeepLinkTarget::Questionnaire, $form->public_id);
    $linkModel = ClientDeepLink::query()->where('case_id', $project->id)->sole();

    useSurface(Surface::PORTAL);

    $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/vertrag")
        ->assertOk();

    $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/fragebogen/{$form->public_id}")
        ->assertOk();

    $this->get("/fragebogen/{$form->share_token}")
        ->assertOk();

    $this->actingAs($contact, 'portal')
        ->get("/link/{$linkModel->public_id}/fragebogen")
        ->assertOk();

    $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/angebot")
        ->assertOk();

    $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}")
        ->assertOk();

    expect($contract->views()->where('counts', true)->count())->toBe(1)
        ->and($contract->views()->sole()->via)->toBe('portal')
        ->and($form->views()->where('counts', true)->count())->toBe(3)
        ->and($form->views()->pluck('via')->sort()->values()->all())->toBe(['link', 'portal', 'portal']);

    useSurface(Surface::ADMIN);
    $admin = staffMember(StaffRole::Admin);

    $projectProps = $this->actingAs($admin, 'staff')
        ->get("/auftraege/{$project->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect(integerIdPaths($projectProps))->toBe([]);

    $byKind = collect($projectProps['documents'])->keyBy('kind');
    expect($byKind->keys()->sort()->values()->all())->toBe(['contract', 'invoice', 'questionnaire', 'quote'])
        ->and($byKind['quote']['viewedAt'])->not->toBeNull()
        ->and($byKind['quote']['viewCount'])->toBe(1)
        ->and($byKind['contract']['viewedAt'])->not->toBeNull()
        ->and($byKind['contract']['viewCount'])->toBe(1)
        ->and($byKind['questionnaire']['viewedAt'])->not->toBeNull()
        ->and($byKind['questionnaire']['viewCount'])->toBe(3)
        ->and($byKind['invoice']['viewedAt'])->not->toBeNull()
        ->and($byKind['invoice']['viewCount'])->toBe(1);

    $contractProps = $this->actingAs($admin, 'staff')
        ->get("/auftraege/{$project->public_id}/vertrag")
        ->assertOk()
        ->viewData('page')['props'];

    expect(integerIdPaths($contractProps))->toBe([])
        ->and($contractProps['views'])->toHaveCount(1)
        ->and(collect($contractProps['timeline'])->pluck('kind')->all())->toContain('viewed');

    $formsProps = $this->actingAs($admin, 'staff')
        ->get("/auftraege/{$project->public_id}/frageboegen")
        ->assertOk()
        ->viewData('page')['props'];

    expect(integerIdPaths($formsProps))->toBe([])
        ->and($formsProps['viewsByForm'][$form->public_id]['viewCount'])->toBe(3)
        ->and($formsProps['viewsByForm'][$form->public_id]['viewedAt'])->not->toBeNull();

    $activity = app(ReadStudioActivity::class)($admin, now()->subDay());
    $texts = collect($activity)->pluck('text')->implode("\n");
    expect($texts)->toContain('Vertrag geöffnet')
        ->and($texts)->toContain('Fragebogen geöffnet');

    // Reader without managePaymentPlan must not see invoices in project documents.
    $reader = staffMember(StaffRole::Reader);
    $readerProps = $this->actingAs($reader, 'staff')
        ->get("/auftraege/{$project->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect(collect($readerProps['documents'])->pluck('kind')->all())->not->toContain('invoice');
});

it('does not count studio portal preview visits as opened on any document type', function () {
    [$project, $contact, $quote, $contract, $form, $invoice] = projectWithAllDocuments();

    app(IssueClientDeepLink::class)($contact, $project, DeepLinkTarget::Questionnaire, $form->public_id);
    $linkModel = ClientDeepLink::query()->where('case_id', $project->id)->sole();

    useSurface(Surface::PORTAL);

    $this->actingAs($contact, 'portal')
        ->withSession(['portal_preview' => true])
        ->get("/projekte/{$project->public_id}/angebot")
        ->assertOk();

    $this->actingAs($contact, 'portal')
        ->withSession(['portal_preview' => true])
        ->get("/projekte/{$project->public_id}/vertrag")
        ->assertOk();

    $this->actingAs($contact, 'portal')
        ->withSession(['portal_preview' => true])
        ->get("/projekte/{$project->public_id}/fragebogen/{$form->public_id}")
        ->assertOk();

    $this->actingAs($contact, 'portal')
        ->withSession(['portal_preview' => true])
        ->get("/link/{$linkModel->public_id}/fragebogen")
        ->assertOk();

    $this->actingAs($contact, 'portal')
        ->withSession(['portal_preview' => true])
        ->get("/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}")
        ->assertOk();

    expect(DocumentView::count())->toBe(5)
        ->and(DocumentView::where('counts', true)->count())->toBe(0);

    useSurface(Surface::ADMIN);
    $admin = staffMember(StaffRole::Admin);

    $projectProps = $this->actingAs($admin, 'staff')
        ->get("/auftraege/{$project->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    foreach ($projectProps['documents'] as $doc) {
        expect($doc['viewedAt'])->toBeNull()
            ->and($doc['viewCount'])->toBe(0);
    }

    $quoteProps = $this->actingAs($admin, 'staff')
        ->get("/angebote/{$quote->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect(collect($quoteProps['timeline'])->pluck('kind')->all())->not->toContain('viewed');

    $contractProps = $this->actingAs($admin, 'staff')
        ->get("/auftraege/{$project->public_id}/vertrag")
        ->assertOk()
        ->viewData('page')['props'];

    expect(collect($contractProps['timeline'])->pluck('kind')->all())->not->toContain('viewed');

    $formsProps = $this->actingAs($admin, 'staff')
        ->get("/auftraege/{$project->public_id}/frageboegen")
        ->assertOk()
        ->viewData('page')['props'];

    expect($formsProps['viewsByForm'][$form->public_id]['viewCount'])->toBe(0)
        ->and($formsProps['viewsByForm'][$form->public_id]['viewedAt'])->toBeNull();

    $activity = app(ReadStudioActivity::class)($admin, now()->subDay());
    expect(collect($activity)->pluck('text')->filter(fn (string $text) => str_contains($text, 'geöffnet'))->all())->toBe([]);
});

it('records no views for expired deep links or unshared questionnaires', function () {
    [$project, $contact, $quote, , $form] = projectWithAllDocuments();

    $unshared = FormInstance::factory()->for($project, 'case')->create([
        'name' => 'Interne Checkliste',
        'shared_at' => null,
    ]);

    app(IssueClientDeepLink::class)($contact, $project, DeepLinkTarget::Quote);
    app(IssueClientDeepLink::class)($contact, $project, DeepLinkTarget::Questionnaire, $form->public_id);

    $quoteLink = ClientDeepLink::query()->where('case_id', $project->id)->where('target', DeepLinkTarget::Quote)->sole();
    $formLink = ClientDeepLink::query()->where('case_id', $project->id)->where('target', DeepLinkTarget::Questionnaire)->sole();
    $quoteLink->forceFill(['expires_at' => now()->subMinute()])->save();
    $formLink->forceFill(['expires_at' => now()->subMinute()])->save();

    useSurface(Surface::PORTAL);

    $this->actingAs($contact, 'portal')
        ->get("/link/{$quoteLink->public_id}/angebot")
        ->assertRedirect('/link/abgelaufen');

    $this->actingAs($contact, 'portal')
        ->get("/link/{$formLink->public_id}/fragebogen")
        ->assertRedirect('/link/abgelaufen');

    $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/fragebogen/{$unshared->public_id}")
        ->assertNotFound();

    $this->get("/fragebogen/{$unshared->share_token}")
        ->assertNotFound();

    expect(DocumentView::count())->toBe(0);
});

it('isolates document views across tenants and unrelated portal contacts', function () {
    [$project, , $quote, $contract, $form] = projectWithAllDocuments();

    $stranger = Contact::factory()->create();
    useSurface(Surface::PORTAL);

    $this->actingAs($stranger, 'portal')
        ->get("/projekte/{$project->public_id}/vertrag")
        ->assertNotFound();

    $this->actingAs($stranger, 'portal')
        ->get("/projekte/{$project->public_id}/fragebogen/{$form->public_id}")
        ->assertNotFound();

    expect(DocumentView::count())->toBe(0);

    $foreignViewId = (string) new Cuid2;
    DB::table('document_views')->insert([
        'tenant_id' => '00000000-0000-4000-8000-00000000dead',
        'public_id' => $foreignViewId,
        'contract_id' => $contract->id,
        'via' => 'portal',
        'counts' => true,
        'viewed_at' => now(),
    ]);

    useSurface(Surface::ADMIN);
    $admin = staffMember(StaffRole::Admin);

    $this->actingAs($admin, 'staff')
        ->patch("/oeffnungen/{$foreignViewId}", ['counts' => false])
        ->assertNotFound();

    $projectProps = $this->actingAs($admin, 'staff')
        ->get("/auftraege/{$project->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    $contractDoc = collect($projectProps['documents'])->firstWhere('kind', 'contract');
    expect($contractDoc['viewCount'])->toBe(0)
        ->and($contractDoc['viewedAt'])->toBeNull();
});

it('authorizes toggling counts on contract and questionnaire document views', function () {
    [$project, $contact, , $contract, $form] = projectWithAllDocuments();

    useSurface(Surface::PORTAL);
    $this->actingAs($contact, 'portal')->get("/projekte/{$project->public_id}/vertrag")->assertOk();
    $this->actingAs($contact, 'portal')->get("/projekte/{$project->public_id}/fragebogen/{$form->public_id}")->assertOk();

    $contractView = $contract->views()->sole();
    $formView = $form->views()->sole();

    useSurface(Surface::ADMIN);
    $reader = staffMember(StaffRole::Reader);

    $this->actingAs($reader, 'staff')
        ->patch("/oeffnungen/{$contractView->public_id}", ['counts' => false])
        ->assertForbidden();

    $this->actingAs($reader, 'staff')
        ->patch("/oeffnungen/{$formView->public_id}", ['counts' => false])
        ->assertForbidden();

    expect($contractView->fresh()->counts)->toBeTrue()
        ->and($formView->fresh()->counts)->toBeTrue();

    $admin = staffMember(StaffRole::Admin);

    $this->actingAs($admin, 'staff')
        ->patch("/oeffnungen/{$contractView->public_id}", ['counts' => false])
        ->assertRedirect();

    $this->actingAs($admin, 'staff')
        ->patch("/oeffnungen/{$formView->public_id}", ['counts' => false])
        ->assertRedirect();

    expect($contractView->fresh()->counts)->toBeFalse()
        ->and($formView->fresh()->counts)->toBeFalse();

    $projectProps = $this->actingAs($admin, 'staff')
        ->get("/auftraege/{$project->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    $byKind = collect($projectProps['documents'])->keyBy('kind');
    expect($byKind['contract']['viewedAt'])->toBeNull()
        ->and($byKind['questionnaire']['viewedAt'])->toBeNull();
});
