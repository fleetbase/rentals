<?php

namespace Fleetbase\Rentals\Support;

use Fleetbase\Models\Setting;
use Illuminate\Support\Arr;

/**
 * A company's Vehicle Rentals settings, stored as one core setting (`rentals.settings`,
 * scoped to the company). Missing keys fall back to the defaults below.
 */
class RentalSettings
{
    public const KEY = 'rentals.settings';

    public const DEFAULTS = [
        // Rental numbers are the prefix followed by the company's next number, e.g. RN-00001.
        'number_prefix'             => 'RN-',
        'default_currency'          => null, // null: the company's currency
        'default_tax_rate'          => 0.0,
        // A return this many minutes late is not charged; a rate plan may set its own.
        'grace_minutes'             => 30,
        // Time kept free before and after every booking, for cleaning and checks.
        'turnaround_buffer_minutes' => 0,
        'distance_unit'             => 'km',
        // Items ticked at check-out and check-in.
        'checklist_items'           => ['Spare tyre', 'Jack and tools', 'Warning triangle', 'Registration papers', 'Clean interior'],
        // Days after a rental closes before licence and identity details are purged.
        'retention_days'            => 365,
        // Keep scans of licences and identity documents. Off: only their numbers and expiry dates.
        'store_document_files'      => true,
        // Set the Fleet-Ops vehicle to in use at check-out and back to available at check-in.
        'sync_vehicle_status'       => true,
        // Store the reference of a contract issued elsewhere instead of producing an agreement.
        'external_contract_mode'    => false,
        // Printed on the agreement the customer signs at check-out. Empty: no terms section.
        'agreement_terms'           => '',
        // Charged per eighth of a tank missing at check-in, in minor units of the rental's currency. 0: no fuel line.
        'refuel_charge_per_eighth'  => 0,
        // Days after the return by which a held deposit is due back to the customer.
        'deposit_refund_days'       => 7,
        // Extras offered with one click when a charge is added: [{type, description, unit_price, tax_rate}].
        'charge_presets'            => [],
        // Hours before the pick-up and the return that staff are reminded. 0 sends none.
        'pickup_reminder_hours'     => 24,
        'return_reminder_hours'     => 3,
        // Email the customer when the rental is confirmed and before the return is due.
        'email_customers'           => true,
    ];

    /**
     * The validation rules for a settings update. Every key is optional.
     *
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'number_prefix'                => ['sometimes', 'nullable', 'string', 'max:20'],
            'default_currency'             => ['sometimes', 'nullable', 'string', 'size:3'],
            'default_tax_rate'             => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'grace_minutes'                => ['sometimes', 'integer', 'min:0', 'max:1440'],
            'turnaround_buffer_minutes'    => ['sometimes', 'integer', 'min:0', 'max:10080'],
            'distance_unit'                => ['sometimes', 'in:km,mi'],
            'checklist_items'              => ['sometimes', 'array', 'max:50'],
            'checklist_items.*'            => ['string', 'max:191'],
            'retention_days'               => ['sometimes', 'integer', 'min:0', 'max:3650'],
            'store_document_files'         => ['sometimes', 'boolean'],
            'sync_vehicle_status'          => ['sometimes', 'boolean'],
            'external_contract_mode'       => ['sometimes', 'boolean'],
            'agreement_terms'              => ['sometimes', 'nullable', 'string', 'max:20000'],
            'refuel_charge_per_eighth'     => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'deposit_refund_days'          => ['sometimes', 'integer', 'min:0', 'max:365'],
            'charge_presets'               => ['sometimes', 'array', 'max:50'],
            'charge_presets.*.type'        => ['required', 'in:extra,damage,cleaning,fine,toll,discount'],
            'charge_presets.*.description' => ['required', 'string', 'max:191'],
            'charge_presets.*.unit_price'  => ['required', 'integer', 'min:0', 'max:100000000'],
            'charge_presets.*.tax_rate'    => ['nullable', 'numeric', 'min:0', 'max:100'],
            'pickup_reminder_hours'        => ['sometimes', 'integer', 'min:0', 'max:72'],
            'return_reminder_hours'        => ['sometimes', 'integer', 'min:0', 'max:72'],
            'email_customers'              => ['sometimes', 'boolean'],
        ];
    }

    /**
     * The company's settings, with defaults for anything not saved.
     *
     * @return array<string, mixed>
     */
    public static function get(): array
    {
        $saved = Setting::lookupCompany(static::KEY, []);

        return static::normalize(array_merge(static::DEFAULTS, is_array($saved) ? Arr::only($saved, array_keys(static::DEFAULTS)) : []));
    }

    /**
     * A company's settings when there is no session, as in scheduled commands.
     *
     * @return array<string, mixed>
     */
    public static function forCompany(string $companyUuid): array
    {
        $saved = Setting::lookupForCompany($companyUuid, static::KEY, []);

        return static::normalize(array_merge(static::DEFAULTS, is_array($saved) ? Arr::only($saved, array_keys(static::DEFAULTS)) : []));
    }

    /**
     * Save the given keys over the current settings and return the result.
     *
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    public static function save(array $changes): array
    {
        $settings = static::normalize(array_merge(static::get(), Arr::only($changes, array_keys(static::DEFAULTS))));
        Setting::configureCompany(static::KEY, $settings);

        return $settings;
    }

    /**
     * One setting.
     */
    public static function value(string $key): mixed
    {
        return static::get()[$key] ?? null;
    }

    /**
     * Give every value its type, and tidy the checklist.
     *
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    protected static function normalize(array $settings): array
    {
        $currency = $settings['default_currency'];

        return array_merge($settings, [
            'number_prefix'             => (string) ($settings['number_prefix'] ?? ''),
            'default_currency'          => is_string($currency) && $currency !== '' ? strtoupper($currency) : null,
            'default_tax_rate'          => (float) $settings['default_tax_rate'],
            'grace_minutes'             => (int) $settings['grace_minutes'],
            'turnaround_buffer_minutes' => (int) $settings['turnaround_buffer_minutes'],
            'retention_days'            => (int) $settings['retention_days'],
            'store_document_files'      => (bool) $settings['store_document_files'],
            'sync_vehicle_status'       => (bool) $settings['sync_vehicle_status'],
            'external_contract_mode'    => (bool) $settings['external_contract_mode'],
            'agreement_terms'           => trim((string) ($settings['agreement_terms'] ?? '')),
            'refuel_charge_per_eighth'  => max(0, (int) ($settings['refuel_charge_per_eighth'] ?? 0)),
            'deposit_refund_days'       => max(0, (int) ($settings['deposit_refund_days'] ?? 7)),
            'pickup_reminder_hours'     => min(72, max(0, (int) ($settings['pickup_reminder_hours'] ?? 24))),
            'return_reminder_hours'     => min(72, max(0, (int) ($settings['return_reminder_hours'] ?? 3))),
            'email_customers'           => (bool) ($settings['email_customers'] ?? true),
            'charge_presets'            => static::presets($settings['charge_presets'] ?? []),
            'checklist_items'           => array_values(array_unique(array_filter(array_map(
                fn ($item) => trim((string) $item),
                (array) $settings['checklist_items']
            ), fn (string $item) => $item !== ''))),
        ]);
    }

    /**
     * Keep the presets that name a manual charge type and a description; prices are whole minor units.
     *
     * @return array<int, array{type: string, description: string, unit_price: int, tax_rate: float|null}>
     */
    protected static function presets(mixed $presets): array
    {
        $types = ['extra', 'damage', 'cleaning', 'fine', 'toll', 'discount'];

        return array_values(array_filter(array_map(function ($preset) use ($types) {
            if (!is_array($preset) || !in_array($preset['type'] ?? null, $types, true) || trim((string) ($preset['description'] ?? '')) === '') {
                return null;
            }

            return [
                'type'        => $preset['type'],
                'description' => trim((string) $preset['description']),
                'unit_price'  => max(0, (int) ($preset['unit_price'] ?? 0)),
                'tax_rate'    => isset($preset['tax_rate']) && $preset['tax_rate'] !== '' ? (float) $preset['tax_rate'] : null,
            ];
        }, (array) $presets)));
    }
}
