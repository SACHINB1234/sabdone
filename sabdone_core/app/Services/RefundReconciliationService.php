<?php

namespace App\Services;

use App\Models\PaymentTransaction;
use App\Models\Wallet;
use App\Models\WalletTransaction;

class RefundReconciliationService
{
    public function recordProviderRefund(
        PaymentTransaction $transaction,
        int $amountMinor,
        string $status = 'completed',
    ): void {
        if ($amountMinor < 1 || ! $transaction->provider_refund_id) {
            return;
        }

        $wallet = Wallet::query()->firstOrCreate(['user_id' => $transaction->user_id]);
        $reference = 'provider-refund:'.$transaction->merchant_reference.':'.$transaction->provider_refund_id;
        WalletTransaction::query()->updateOrCreate(['reference' => $reference], [
            'wallet_id' => $wallet->id,
            'type' => 'refund',
            'amount' => number_format($amountMinor / 100, 2, '.', ''),
            'reference' => $reference,
            'description' => ucfirst($transaction->provider).' refund reconciliation for booking '
                .$transaction->booking->reference.'; paid externally, not credited to SabDone Wallet',
            'status' => $status,
        ]);
    }
}
