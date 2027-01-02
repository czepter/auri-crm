<?php

namespace App\Payments\Support;

use App\Models\StudioSettings;
use App\Payments\Data\PortalInstallmentData;
use Carbon\Carbon;

/** T-07: Stripe as an optional capability, with a key pair per mode. */
final class PaymentSettings
{
    /**
     * Whether a key pair exists for the given mode — the settings screen's
     * own "already configured" indicator, so the write-only key fields can
     * say that much without ever echoing a value back. Never used to decide
     * whether Stripe may actually be called; that is activeStripeSecretKey()'s
     * job.
     */
    public static function hasStripeKeys(string $mode): bool
    {
        return self::key($mode, 'publishable') !== null && self::key($mode, 'secret') !== null;
    }

    /**
     * The secret key for whichever mode is active, decrypted by the model's
     * own `encrypted` cast. Nothing ever prints this value; see
     * StudioSettingsAdminTest's "the Stripe secret key never appears in any
     * response body" coverage.
     */
    public static function activeStripeSecretKey(): ?string
    {
        return self::key(StudioSettings::current()->payments_stripe_mode, 'secret');
    }

    public static function liveStripeSecretKey(): ?string
    {
        return self::key('live', 'secret');
    }

    public static function testStripeSecretKey(): ?string
    {
        return self::key('test', 'secret');
    }

    /** Picks the key matching a Checkout Session prefix so mode switches still talk to the right Stripe mode. */
    public static function stripeSecretKeyForSession(?string $sessionId): ?string
    {
        if ($sessionId !== null && str_starts_with($sessionId, 'cs_live_')) {
            $live = self::liveStripeSecretKey();

            return $live !== null && (str_starts_with($live, 'sk_live_') || str_starts_with($live, 'rk_live_'))
                ? $live
                : null;
        }

        if ($sessionId !== null && str_starts_with($sessionId, 'cs_test_')) {
            $test = self::testStripeSecretKey();

            return $test !== null && (str_starts_with($test, 'sk_test_') || str_starts_with($test, 'rk_test_'))
                ? $test
                : null;
        }

        return self::activeStripeSecretKey();
    }

    public static function activeStripePublishableKey(): ?string
    {
        return self::key(StudioSettings::current()->payments_stripe_mode, 'publishable');
    }

    /**
     * What the portal offers "Bezahlen" for: a rate on an issued invoice
     * (AURIC-94), a payment method exists, and the rate is late, due within
     * 14 days, or can only be transferred anyway. $row comes from
     * PortalPaymentPlanData::forCase(), the one place that sets portalState.
     */
    public static function payableNow(PortalInstallmentData $row): bool
    {
        if (! in_array($row->portalState, ['open', 'overdue'], true) || $row->stripeProcessing) {
            return false;
        }

        $settings = StudioSettings::current();
        $stripe = (bool) $settings->payments_stripe_enabled && $row->stripePayable;
        $iban = filled($settings->bank_iban);

        return ($stripe || $iban)
            && ($row->isLate || Carbon::parse($row->payableOn)->lte(today()->addDays(14)) || ! $stripe);
    }

    /** Anything but 'live' reads the test pair. */
    private static function key(string $mode, string $kind): ?string
    {
        return StudioSettings::current()->{'payments_stripe_'.($mode === 'live' ? 'live' : 'test')."_{$kind}_key"};
    }
}
