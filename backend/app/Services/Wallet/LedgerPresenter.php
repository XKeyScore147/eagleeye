<?php

namespace App\Services\Wallet;

use App\Models\WalletLedgerEntry;
use App\Support\Money;

final class LedgerPresenter
{
    public const TYPE_LABELS = [
        'recharge' => 'Recharge',
        'manual_credit' => 'Credit',
        'verification_charge' => 'Check charge',
        'manual_credit_reversal' => 'Reversal',
        'payment_refund' => 'Refund',
        'payment_dispute' => 'Dispute',
    ];

    public static function forCustomer(WalletLedgerEntry $e): array
    {
        return [
            'id' => $e->id,
            'direction' => $e->direction,
            'category' => $e->category,
            'type_label' => self::TYPE_LABELS[$e->category] ?? ucfirst(str_replace('_', ' ', $e->category)),
            'label' => $e->label,
            'amount' => Money::toArray($e->signedAmount()),
            'balance_after' => Money::toArray((int) $e->balance_after_paise),
            'reference' => match ($e->category) {
                'verification_charge' => str_replace('verification:', '', $e->posting_reference),
                default => $e->external_reference ?? 'TX-'.str_pad((string) $e->id, 8, '0', STR_PAD_LEFT),
            },
            'reason' => in_array($e->category, ['manual_credit', 'manual_credit_reversal'], true) ? $e->reason : null,
            'created_at' => $e->created_at?->toIso8601String(),
        ];
    }

    public static function forAdmin(WalletLedgerEntry $e): array
    {
        return self::forCustomer($e) + [
            'posting_reference' => $e->posting_reference,
            'method' => $e->method,
            'external_reference' => $e->external_reference,
            'admin' => $e->admin?->name,
            'reverses_entry_id' => $e->reverses_entry_id,
            'reason' => $e->reason,
            'reversible' => $e->category === 'manual_credit' && ! WalletLedgerEntry::where('reverses_entry_id', $e->id)->exists()
                && ! \App\Models\BillingReviewItem::where('subject_type', 'ledger_entry')->where('subject_id', $e->id)->exists(),
        ];
    }
}
