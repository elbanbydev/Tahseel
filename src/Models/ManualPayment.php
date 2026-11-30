<?php

declare(strict_types=1);

namespace Tahseel\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Tahseel\Enums\ManualPaymentStatus;

/**
 * One manual payment: a transfer the customer makes and a human confirms.
 *
 * Every column is written explicitly by the package, never from request input,
 * so the model refuses mass assignment outright. An amount or a status that
 * came from a form is exactly the bug this table must not have.
 *
 * @property int $id
 * @property string $reference
 * @property string $method
 * @property string $method_label
 * @property string $account
 * @property ManualPaymentStatus $status
 * @property string $merchant_reference
 * @property int $amount_minor
 * @property string $currency
 * @property string|null $customer_name
 * @property string|null $customer_phone
 * @property string|null $customer_email
 * @property string|null $transfer_reference
 * @property string|null $proof_path
 * @property Carbon|null $submitted_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $decided_at
 * @property string|null $decided_by
 * @property string|null $decision_note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class ManualPayment extends Model
{
    protected $table = 'tahseel_manual_payments';

    /**
     * Nothing is mass assignable. Rows are built through open() and changed
     * through forceFill() inside the package, so a stray ->fill($request->all())
     * in an application can never set an amount or a status.
     *
     * @var list<string>
     */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ManualPaymentStatus::class,
            'amount_minor' => 'integer',
            'submitted_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function open(array $attributes): self
    {
        $payment = new self;
        $payment->forceFill($attributes + ['status' => ManualPaymentStatus::Pending->value]);
        $payment->save();

        return $payment;
    }

    public function hasExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * A payment can still be decided: not final, and not past its window.
     */
    public function isDecidable(): bool
    {
        return $this->status->isOpen() && ! $this->hasExpired();
    }

    /**
     * The amount as the caller wrote it, for display only.
     */
    public function amountLabel(): string
    {
        return sprintf('%d.%02d %s', intdiv($this->amount_minor, 100), $this->amount_minor % 100, $this->currency);
    }
}
