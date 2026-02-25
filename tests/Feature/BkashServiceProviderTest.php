<?php

use Frolax\PaymentBkash\BkashGatewayAddon;
use Frolax\PaymentBkash\BkashServiceProvider;

test('bkash service provider registers the gateway and config', function () {
    $provider = new BkashServiceProvider(app());

    // Call register to merge config
    $provider->register();

    expect(config('payments.gateways.bkash'))->toBeArray();
});

test('bkash service provider returns addon class', function () {
    $provider = new BkashServiceProvider(app());

    expect($provider->gatewayAddon())->toBeInstanceOf(BkashGatewayAddon::class);
});
