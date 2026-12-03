<?php

namespace App\Services;

use App\Models\PaymentGateway;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PaymentGatewayManager
{
    public function configured(string $provider): bool
    {
        $credentials = config("services.payments.{$provider}", []);

        return is_array($credentials) && count($credentials) > 0
            && collect($credentials)->every(fn ($value) => is_string($value) && trim($value) !== '');
    }

    public function active(): PaymentGateway
    {
        $gateway = PaymentGateway::query()
            ->where('is_active', true)
            ->first();

        if (! $gateway || ! $this->configured($gateway->provider)) {
            throw new RuntimeException('No configured payment gateway is active.');
        }

        return $gateway;
    }

    public function activate(string $provider): PaymentGateway
    {
        return DB::transaction(function () use ($provider) {
            $gateway = PaymentGateway::query()->where('provider', $provider)->lockForUpdate()->firstOrFail();
            if (! $this->configured($provider)) {
                throw new RuntimeException("The {$provider} gateway must be configured before it can be activated.");
            }

            PaymentGateway::query()->where('is_active', true)->update(['is_active' => false]);
            $gateway->update(['is_active' => true, 'is_configured' => true]);

            return $gateway->fresh();
        });
    }
}
