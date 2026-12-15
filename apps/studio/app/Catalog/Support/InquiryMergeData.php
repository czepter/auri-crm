<?php

namespace App\Catalog\Support;

use App\Catalog\Enums\PortalPriceMode;
use App\Catalog\Models\Package;
use App\Catalog\Models\PackageItem;
use App\Crm\Actions\CheckDateAvailability;
use App\Crm\Data\DateConflictData;
use App\Crm\Models\ClientCase;
use App\Documents\Support\DocumentMergeData;
use App\Models\StudioSettings;
use App\Models\User;

/** The blocks only the inquiry rule reads; documents and invoices never carry them. */
class InquiryMergeData
{
    public function __construct(private readonly CheckDateAvailability $availability) {}

    /** @return array{inquiry: array{availability: string, package: string}} */
    public function forCase(ClientCase $case): array
    {
        return ['inquiry' => [
            'availability' => $this->availability($case),
            'package' => $this->package($case),
        ]];
    }

    private function availability(ClientCase $case): string
    {
        $date = $case->primaryShoot?->date;

        if ($date === null) {
            return '';
        }

        // A competing inquiry does not take the day, and one absent colleague only does when there is no other.
        $taken = collect($this->availability->forDate($date->format('Y-m-d'), $case))->contains(
            fn (DateConflictData $conflict) => match ($conflict->source) {
                'shoot' => $conflict->booked,
                'absence' => User::soloStudio(),
                default => true,
            },
        );

        return strtr(
            config('automation.inquiry_reply.'.($taken ? 'date_taken' : 'date_free'))[StudioSettings::current()->client_register],
            [':date' => $date->format('d.m.Y')],
        );
    }

    private function package(ClientCase $case): string
    {
        $type = $case->type?->key;

        $package = $case->lead?->package ?? ($type === null ? null : Package::query()->active()
            ->where('project_type_key', $type)
            ->with('items')
            ->get()
            ->sortBy(fn (Package $package) => [$this->price($package), $package->name])
            ->first());

        if ($package === null) {
            return '';
        }

        $price = $package->portal_price_mode === PortalPriceMode::OnRequest ? 0 : $this->price($package);

        if ($price === 0) {
            return strtr(config('automation.inquiry_reply.package'), [':package' => $package->name]);
        }

        $from = $package->portal_price_mode === PortalPriceMode::From || $package->hasSlider();

        return strtr(config('automation.inquiry_reply.package_priced'), [
            ':package' => $package->name,
            ':price' => ($from ? 'ab ' : '').DocumentMergeData::money($price),
        ]);
    }

    private function price(Package $package): int
    {
        return $package->items
            ->filter(fn (PackageItem $item) => ! $item->selectable || $item->selected)
            ->sum(fn (PackageItem $item) => (int) $item->unit_price * $item->quantity)
            + ($package->hours ?? $package->min_hours ?? 0) * (int) $package->hourly_rate;
    }
}
