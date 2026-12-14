<?php

namespace Fleetbase\Rentals\Support\Reporting;

use Fleetbase\Support\Reporting\Contracts\ReportSchema;
use Fleetbase\Support\Reporting\ReportSchemaRegistry;
use Fleetbase\Support\Reporting\Schema\Column;
use Fleetbase\Support\Reporting\Schema\Relationship;
use Fleetbase\Support\Reporting\Schema\Table;

/**
 * The rental tables offered to the report builder under the extension name `rentals`: rentals,
 * bookings, charges, damage and handovers, each joined to the vehicle and, where it has one, the
 * rental. The registry returns these only to a builder that asks for `rentals`, so they appear on
 * the Rentals custom reports page and not under Fleet-Ops. Queries are scoped to the caller's
 * company by the report converter.
 *
 * Money columns are integer minor units in the rental's currency.
 */
class RentalsReportSchema implements ReportSchema
{
    public const EXTENSION = 'rentals';

    public function registerReportSchema(ReportSchemaRegistry $registry): void
    {
        $registry->registerTable($this->rentals());
        $registry->registerTable($this->bookings());
        $registry->registerTable($this->charges());
        $registry->registerTable($this->damages());
        $registry->registerTable($this->handovers());
    }

    protected function rentals(): Table
    {
        return $this->table('rentals', 'Rentals', 'Every rental from quote to closed, with its dates, money and deposit')
            ->excludeColumns(['uuid', 'company_uuid', 'created_by_uuid', 'customer_uuid', 'renter_profile_uuid', 'vehicle_uuid', 'rate_plan_uuid', 'pickup_place_uuid', 'return_place_uuid', 'invoice_uuid', 'agreement_file_uuid', 'statement_file_uuid', 'deleted_at', 'meta', 'rates', 'terms'])
            ->columns([
                Column::make('number', 'string')->label('Number')->searchable()->filterable()->sortable(),
                Column::make('status', 'string')->label('Status')->filterable()->sortable()->aggregatable()->transformer(fn ($value) => $this->label($value)),
                Column::make('pickup_at', 'datetime')->label('Pick-up (planned)')->filterable()->sortable()->aggregatable(),
                Column::make('return_due_at', 'datetime')->label('Return due')->filterable()->sortable()->aggregatable(),
                Column::make('picked_up_at', 'datetime')->label('Picked up')->filterable()->sortable()->aggregatable(),
                Column::make('returned_at', 'datetime')->label('Returned')->filterable()->sortable()->aggregatable(),
                Column::make('closed_at', 'datetime')->label('Closed')->filterable()->sortable()->aggregatable(),
                Column::make('paid_at', 'datetime')->label('Paid')->filterable()->sortable(),
                Column::make('cancelled_at', 'datetime')->label('Cancelled')->filterable()->sortable(),
                Column::make('cancel_reason', 'string')->label('Cancel reason')->searchable(),
                Column::make('currency', 'string')->label('Currency')->filterable()->aggregatable(),
                Column::make('estimated_total', 'integer')->label('Estimated total (minor units)')->sortable()->aggregatable(),
                Column::make('total', 'integer')->label('Total (minor units)')->sortable()->aggregatable(),
                Column::make('deposit_amount', 'integer')->label('Deposit (minor units)')->sortable()->aggregatable(),
                Column::make('deposit_applied', 'integer')->label('Deposit paid towards the invoice (minor units)')->aggregatable(),
                Column::make('deposit_status', 'string')->label('Deposit status')->filterable()->aggregatable()->transformer(fn ($value) => $this->label($value)),
                Column::make('deposit_method', 'string')->label('Deposit paid by')->filterable()->aggregatable()->transformer(fn ($value) => $this->label($value)),
                Column::make('deposit_refund_due_at', 'datetime')->label('Deposit refund due')->filterable()->sortable(),
                Column::make('external_contract_ref', 'string')->label('External contract reference')->searchable()->filterable(),
                Column::make('created_at', 'datetime')->label('Created')->filterable()->sortable()->aggregatable(),
            ])
            ->relationships([
                $this->vehicle('vehicle_uuid'),
                Relationship::hasAutoJoin('customer', 'contacts')
                    ->label('Customer')
                    ->description('The customer, when it is a contact')
                    ->localKey('customer_uuid')
                    ->foreignKey('uuid')
                    ->columns([
                        Column::make('name', 'string')->label('Name'),
                        Column::make('email', 'string')->label('Email'),
                        Column::make('phone', 'string')->label('Phone'),
                    ]),
                Relationship::hasAutoJoin('rate_plan', 'rental_rate_plans')
                    ->label('Rate plan')
                    ->localKey('rate_plan_uuid')
                    ->foreignKey('uuid')
                    ->columns([Column::make('name', 'string')->label('Name')]),
            ]);
    }

    protected function bookings(): Table
    {
        return $this->table('rental_bookings', 'Rental bookings', 'The time each vehicle is held, by a rental or a block')
            ->excludeColumns(['uuid', 'company_uuid', 'created_by_uuid', 'vehicle_uuid', 'rental_uuid', 'deleted_at', 'meta'])
            ->columns([
                Column::make('kind', 'string')->label('Kind')->filterable()->aggregatable()->transformer(fn ($value) => $this->label($value)),
                Column::make('status', 'string')->label('Status')->filterable()->aggregatable()->transformer(fn ($value) => $this->label($value)),
                Column::make('starts_at', 'datetime')->label('Starts')->filterable()->sortable()->aggregatable(),
                Column::make('ends_at', 'datetime')->label('Ends')->filterable()->sortable()->aggregatable(),
                Column::make('reason', 'string')->label('Reason')->searchable(),
            ])
            ->relationships([$this->vehicle('vehicle_uuid'), $this->rental()]);
    }

    protected function charges(): Table
    {
        return $this->table('rental_charges', 'Rental charges', 'The lines each rental is billed for: the rental itself, extras, fees, damage and discounts')
            ->excludeColumns(['uuid', 'company_uuid', 'created_by_uuid', 'rental_uuid', 'deleted_at', 'meta'])
            ->columns([
                Column::make('type', 'string')->label('Type')->filterable()->sortable()->aggregatable()->transformer(fn ($value) => $this->label($value)),
                Column::make('description', 'string')->label('Description')->searchable(),
                Column::make('quantity', 'decimal')->label('Quantity')->aggregatable(),
                Column::make('unit_price', 'integer')->label('Unit price (minor units)')->aggregatable(),
                Column::make('tax_rate', 'decimal')->label('Tax rate (%)')->filterable(),
                Column::make('amount', 'integer')->label('Amount before tax (minor units)')->sortable()->aggregatable(),
                Column::make('source', 'string')->label('Added by')->filterable()->aggregatable()->transformer(fn ($value) => $value === 'system' ? 'Worked out' : 'Staff'),
                Column::make('waived_at', 'datetime')->label('Waived')->filterable(),
                Column::make('invoiced_at', 'datetime')->label('Invoiced')->filterable(),
                Column::make('created_at', 'datetime')->label('Added')->filterable()->sortable()->aggregatable(),
            ])
            ->relationships([$this->rental()]);
    }

    protected function damages(): Table
    {
        return $this->table('rental_damages', 'Rental damage', 'Damage recorded at check-out and check-in, with its severity and estimated cost')
            ->excludeColumns(['uuid', 'company_uuid', 'created_by_uuid', 'rental_uuid', 'handover_uuid', 'vehicle_uuid', 'deleted_at', 'meta'])
            ->columns([
                Column::make('area', 'string')->label('Area')->searchable()->filterable()->aggregatable(),
                Column::make('description', 'string')->label('Description')->searchable(),
                Column::make('severity', 'string')->label('Severity')->filterable()->aggregatable()->transformer(fn ($value) => $this->label($value)),
                Column::make('pre_existing', 'boolean')->label('Known before the rental')->filterable()->aggregatable(),
                Column::make('chargeable', 'boolean')->label('Charged to the customer')->filterable()->aggregatable(),
                Column::make('estimated_cost', 'integer')->label('Estimated cost (minor units)')->sortable()->aggregatable(),
                Column::make('created_at', 'datetime')->label('Recorded')->filterable()->sortable()->aggregatable(),
            ])
            ->relationships([$this->vehicle('vehicle_uuid'), $this->rental()]);
    }

    protected function handovers(): Table
    {
        return $this->table('rental_handovers', 'Rental handovers', 'Check-outs and check-ins, with the odometer and fuel readings')
            ->excludeColumns(['uuid', 'company_uuid', 'created_by_uuid', 'rental_uuid', 'performed_by_uuid', 'customer_signature_file_uuid', 'staff_signature_file_uuid', 'signature_evidence', 'checklist', 'deleted_at', 'meta'])
            ->columns([
                Column::make('kind', 'string')->label('Kind')->filterable()->aggregatable()->transformer(fn ($value) => $value === 'check_out' ? 'Check-out' : 'Check-in'),
                Column::make('performed_at', 'datetime')->label('Done at')->filterable()->sortable()->aggregatable(),
                Column::make('odometer', 'integer')->label('Odometer')->sortable()->aggregatable(),
                Column::make('fuel_level', 'integer')->label('Fuel (%)')->aggregatable(),
                Column::make('signer_name', 'string')->label('Signed by')->searchable(),
                Column::make('signed_at', 'datetime')->label('Signed at')->filterable()->sortable(),
                Column::make('notes', 'string')->label('Notes')->searchable(),
            ])
            ->relationships([$this->rental()]);
    }

    protected function table(string $name, string $label, string $description): Table
    {
        return Table::make($name)
            ->label($label)
            ->description($description)
            ->category('Rentals')
            ->extension(static::EXTENSION)
            ->softDeletes()
            ->maxRows(50000)
            ->cacheTtl(3600);
    }

    protected function vehicle(string $localKey): Relationship
    {
        return Relationship::hasAutoJoin('vehicle', 'vehicles')
            ->label('Vehicle')
            ->localKey($localKey)
            ->foreignKey('uuid')
            ->columns([
                Column::make('name', 'string')->label('Name'),
                Column::make('plate_number', 'string')->label('Plate'),
                Column::make('make', 'string')->label('Make'),
                Column::make('model', 'string')->label('Model'),
                Column::make('year', 'string')->label('Year'),
            ]);
    }

    protected function rental(): Relationship
    {
        return Relationship::hasAutoJoin('rental', 'rentals')
            ->label('Rental')
            ->localKey('rental_uuid')
            ->foreignKey('uuid')
            ->columns([
                Column::make('number', 'string')->label('Number'),
                Column::make('status', 'string')->label('Status'),
                Column::make('currency', 'string')->label('Currency'),
                Column::make('picked_up_at', 'datetime')->label('Picked up'),
                Column::make('returned_at', 'datetime')->label('Returned'),
            ]);
    }

    /** "no_show" → "No show". */
    protected function label(?string $value): ?string
    {
        return $value === null ? null : ucfirst(str_replace('_', ' ', $value));
    }
}
