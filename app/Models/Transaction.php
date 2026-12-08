<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class Transaction extends Model
{
    public const TYPES = ['deposit', 'withdraw', 'game_fee', 'tournament_fee', 'prize', 'refund'];

    protected $fillable = [
        'wallet_id',
        'type',
        'amount',
        'platform_fee',
        'payment_reference',
        'game_id',
        'tournament_id',
    ];

    protected $casts = [
        'amount' => 'float',
        'platform_fee' => 'float',
        'game_id' => 'integer',
        'tournament_id' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Financial transactions are immutable and cannot be modified.');
        });

        static::deleting(function () {
            throw new LogicException('Financial transactions are immutable and cannot be deleted.');
        });
    }

    public function getPaymentReferenceAttribute($value): ?string
    {
        if (empty($value) || str_contains($value, '***')) {
            return $value;
        }

        if (!str_contains($value, ':')) {
            return $value;
        }

        [$method, $reference] = explode(':', $value, 2);

        $masked = match (strtoupper(trim($method))) {
            'VISA' => str_repeat('*', max(0, strlen($reference) - 4)) . substr($reference, -4),
            'IBAN' => strlen($reference) > 8
                ? substr($reference, 0, 4) . str_repeat('*', strlen($reference) - 8) . substr($reference, -4)
                : $reference,
            'MBWAY' => str_repeat('*', max(0, strlen($reference) - 3)) . substr($reference, -3),
            'PAYPAL' => str_contains($reference, '@')
                ? preg_replace_callback('/^([^@]{1,2})([^@]*)(@.+)$/', fn ($m) => $m[1] . '***' . $m[3], $reference)
                : $reference,
            'MB' => str_contains($reference, '-')
                ? explode('-', $reference, 2)[0] . '-******' . substr($reference, -3)
                : $reference,
            default => strlen($reference) > 4
                ? str_repeat('*', strlen($reference) - 4) . substr($reference, -4)
                : $reference,
        };

        return "{$method}:{$masked}";
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }
}