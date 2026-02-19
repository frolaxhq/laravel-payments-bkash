<?php

declare(strict_types=1);

namespace Frolax\PaymentBkash;

use Frolax\Payment\Contracts\GatewayAddonContract;

class BkashGatewayAddon implements GatewayAddonContract
{
    public function gatewayKey(): string
    {
        return 'bkash';
    }

    public function displayName(): string
    {
        return 'bKash';
    }

    public function driverClass(): string|callable
    {
        return BkashDriver::class;
    }

    public function capabilities(): array
    {
        return [
            'redirect',
            'webhook',
            'refund',
            'status_query',
        ];
    }

    public function credentialSchema(): array
    {
        return [
            'username' => 'required',
            'password' => 'required',
            'app_key' => 'required',
            'app_secret' => 'required',
        ];
    }

    public function defaultConfig(): array
    {
        return [
            'sandbox_url' => 'https://tokenized.sandbox.bka.sh/v1.2.0-beta',
            'base_url' => 'https://tokenized.pay.bka.sh/v1.2.0-beta',
        ];
    }
}
