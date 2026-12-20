<?php

namespace App\Integration\Http\Controllers;

use App\Concerns\AuthorizesStaffSettings;
use App\Enums\Capability;
use App\Http\Controllers\Controller;
use App\Integration\Actions\RemoveIntegration;
use App\Integration\Actions\SaveIntegration;
use App\Integration\Actions\TestIntegration;
use App\Integration\Data\IntegrationStatusData;
use App\Integration\Enums\IntegrationKind;
use App\Integration\Models\StudioIntegration;
use App\Integration\Support\AiClient;
use App\Integration\Support\IntegrationCipher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * AURIC-172. status() is read by staff, the workflow editor and api tokens;
 * everything that writes or decrypts is ManageSettings on the staff surface.
 */
class StudioIntegrationController extends Controller
{
    use AuthorizesStaffSettings;

    public function status(): JsonResponse
    {
        $configured = IntegrationCipher::fromConfig()->configured();
        $rows = StudioIntegration::query()->get()->keyBy(fn (StudioIntegration $i) => $i->kind->value);

        return response()->json(['data' => [
            'configured' => $configured,
            'integrations' => array_map(
                fn (IntegrationKind $kind) => IntegrationStatusData::fromModel($kind, $rows->get($kind->value), $configured),
                IntegrationKind::cases(),
            ),
        ]]);
    }

    /** AURIC-174: every staff role sees the status; ManageSettings edits. */
    public function edit(): InertiaResponse
    {
        return Inertia::render('Settings/Ai', [
            'ai' => self::aiStatus(),
            'configured' => IntegrationCipher::fromConfig()->configured(),
            'canManage' => auth('staff')->user()?->can(Capability::ManageSettings->value) ?? false,
            'models' => AiClient::MODELS,
        ]);
    }

    public static function aiStatus(): IntegrationStatusData
    {
        return IntegrationStatusData::fromModel(
            IntegrationKind::Ai,
            StudioIntegration::query()->where('kind', IntegrationKind::Ai)->first(),
            IntegrationCipher::fromConfig()->configured(),
        );
    }

    public function update(Request $request, IntegrationKind $kind, SaveIntegration $save): JsonResponse
    {
        $this->authorizeSettings();
        $this->ensureConfigured();

        $input = $request->validate([
            'secret' => ['sometimes', 'nullable', 'string', 'min:8', 'max:2000'],
            'enabled' => ['sometimes', 'boolean'],
            'config' => ['sometimes', 'array:'.implode(',', self::configKeys($kind))],
            'config.provider' => [Rule::in(AiClient::PROVIDERS)],
            'config.*' => ['nullable', 'string', 'max:200'],
        ]);

        $integration = $save(auth('staff')->user(), $kind, $input);

        return response()->json(['data' => IntegrationStatusData::fromModel($kind, $integration, true)]);
    }

    public function test(IntegrationKind $kind, TestIntegration $test): JsonResponse
    {
        $this->authorizeSettings();
        $this->ensureConfigured();

        $integration = $test(StudioIntegration::query()->where('kind', $kind)->firstOrFail(), auth('staff')->user());

        return response()->json(['data' => IntegrationStatusData::fromModel($kind, $integration, true)]);
    }

    public function destroy(IntegrationKind $kind, RemoveIntegration $remove): Response
    {
        $this->authorizeSettings();

        $remove(auth('staff')->user(), $kind);

        return response()->noContent();
    }

    /** @return list<string> */
    private static function configKeys(IntegrationKind $kind): array
    {
        return match ($kind) {
            IntegrationKind::Ai => ['provider', 'model'],
            IntegrationKind::WhatsappZernio => ['account_id', 'phone_number'],
        };
    }

    private function ensureConfigured(): void
    {
        abort_unless(IntegrationCipher::fromConfig()->configured(), 409, 'Integrationen sind nicht konfiguriert.');
    }
}
