<?php

namespace Fleetbase\Rentals\Tests\Support;

use Fleetbase\Casts\Money;
use Fleetbase\Rentals\Invoicing\LedgerInvoiceRaiser;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Str;

/**
 * Ledger is not a dependency of the package, so its invoice, item, service and paid event are
 * stood in for here, with the behaviour the raiser relies on: the item amounts go through
 * core's Money cast (which drops a minus sign, as in Ledger), totals are summed from the stored
 * items, and an invoice turning paid dispatches the paid event.
 *
 * The real Ledger is exercised against the running API instead. The stand-ins live under the
 * tests' namespace, so Ledger still reads as not installed to every other test.
 */
class LedgerStandIns
{
    public static function boot(): StandInLedgerRaiser
    {
        $schema = Capsule::connection('testing')->getSchemaBuilder();
        $schema->create('ledger_invoices', function (Blueprint $table) {
            $table->increments('id');
            $table->string('uuid')->unique();
            $table->string('public_id')->nullable();
            $table->string('company_uuid')->nullable();
            $table->string('created_by_uuid')->nullable();
            $table->string('customer_uuid')->nullable();
            $table->string('customer_type')->nullable();
            $table->string('number')->nullable();
            $table->timestamp('date')->nullable();
            $table->string('currency')->nullable();
            $table->string('status')->default('draft');
            $table->text('notes')->nullable();
            $table->bigInteger('subtotal')->default(0);
            $table->bigInteger('tax')->default(0);
            $table->bigInteger('total_amount')->default(0);
            $table->bigInteger('amount_paid')->default(0);
            $table->bigInteger('balance')->default(0);
            $table->text('meta')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });
        $schema->create('ledger_invoice_items', function (Blueprint $table) {
            $table->increments('id');
            $table->string('uuid')->unique();
            $table->string('invoice_uuid');
            $table->string('description')->nullable();
            $table->integer('quantity')->default(1);
            $table->bigInteger('unit_price')->default(0);
            $table->bigInteger('amount')->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->bigInteger('tax_amount')->default(0);
            $table->text('meta')->nullable();
            $table->timestamps();
        });

        StandInInvoiceService::reset();
        app()->instance(StandInInvoiceService::class, new StandInInvoiceService());

        return new StandInLedgerRaiser();
    }
}

class StandInLedgerRaiser extends LedgerInvoiceRaiser
{
    public const INVOICE      = StandInInvoice::class;
    public const INVOICE_ITEM = StandInInvoiceItem::class;
    public const SERVICE      = StandInInvoiceService::class;
}

class StandInInvoicePaid
{
    public function __construct(public StandInInvoice $invoice)
    {
    }
}

class StandInInvoice extends Model
{
    protected $table   = 'ledger_invoices';
    protected $guarded = [];
    protected $casts   = ['meta' => 'array', 'date' => 'datetime', 'paid_at' => 'datetime', 'subtotal' => Money::class, 'tax' => Money::class, 'total_amount' => Money::class];

    protected static function booted(): void
    {
        static::creating(function (self $invoice) {
            $invoice->uuid ??= (string) Str::uuid();
            $invoice->public_id ??= 'invoice_' . Str::random(7);
            $invoice->number ??= 'INV-' . str_pad((string) (static::query()->count() + 1), 6, '0', STR_PAD_LEFT);
        });
        static::updated(function (self $invoice) {
            if ($invoice->wasChanged('status') && $invoice->status === 'paid') {
                event(new StandInInvoicePaid($invoice));
            }
        });
    }

    public function items(): HasMany
    {
        return $this->hasMany(StandInInvoiceItem::class, 'invoice_uuid', 'uuid');
    }

    public function calculateTotals(): void
    {
        $this->subtotal     = (int) $this->items()->sum('amount');
        $this->tax          = (int) $this->items()->sum('tax_amount');
        $this->total_amount = (int) $this->items()->sum('amount') + (int) $this->items()->sum('tax_amount');
        $this->balance      = $this->total_amount - (int) $this->amount_paid;
    }

    public function markAsPaid(): void
    {
        $this->status  = 'paid';
        $this->paid_at = now();
        $this->save();
    }
}

class StandInInvoiceItem extends Model
{
    protected $table   = 'ledger_invoice_items';
    protected $guarded = [];
    protected $casts   = ['meta' => 'array', 'unit_price' => Money::class, 'amount' => Money::class, 'tax_amount' => Money::class];

    protected static function booted(): void
    {
        static::creating(fn (self $item) => $item->uuid ??= (string) Str::uuid());
    }
}

class StandInInvoiceService
{
    public static array $revenue  = [];
    public static array $sent     = [];
    public static array $payments = [];
    public static bool $failSend  = false;

    public static function reset(): void
    {
        static::$revenue  = [];
        static::$sent     = [];
        static::$payments = [];
        static::$failSend = false;
    }

    public function recogniseRevenue(StandInInvoice $invoice): void
    {
        static::$revenue[] = [$invoice->uuid, (int) $invoice->total_amount];
    }

    public function autoSendOnCreation(StandInInvoice $invoice): StandInInvoice
    {
        if (static::$failSend) {
            throw new \RuntimeException('Mail is not configured.');
        }

        static::$sent[] = $invoice->uuid;

        return $invoice;
    }

    public function recordPayment(StandInInvoice $invoice, int $amount, array $options = []): StandInInvoice
    {
        static::$payments[] = [$invoice->uuid, $amount, $options];

        $invoice->amount_paid = (int) $invoice->amount_paid + $amount;
        $invoice->balance     = (int) $invoice->total_amount - $invoice->amount_paid;
        if ($invoice->balance <= 0) {
            $invoice->markAsPaid();
        } else {
            $invoice->status = 'partial';
            $invoice->save();
        }

        return $invoice;
    }
}
