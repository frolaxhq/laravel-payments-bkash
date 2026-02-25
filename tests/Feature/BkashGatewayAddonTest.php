<?php

use Frolax\Payment\Contracts\SupportsHostedRedirect;
use Frolax\Payment\Contracts\SupportsRefund;
use Frolax\Payment\Contracts\SupportsStatusQuery;
use Frolax\Payment\Contracts\SupportsWebhookVerification;
use Frolax\PaymentBkash\BkashDriver;
use Frolax\PaymentBkash\BkashGatewayAddon;

test('bkash gateway addon returns correct gateway key', function () {
    $addon = new BkashGatewayAddon;
    expect($addon->gatewayKey())->toBe('bkash');
});

test('bkash gateway addon returns correct display name', function () {
    $addon = new BkashGatewayAddon;
    expect($addon->displayName())->toBe('bKash');
});

test('bkash gateway addon returns correct driver class', function () {
    $addon = new BkashGatewayAddon;
    expect($addon->driverClass())->toBe(BkashDriver::class);
});

test('bkash gateway addon reports capabilities', function () {
    $addon = new BkashGatewayAddon;
    expect($addon->capabilities())
        ->toBeArray()
        ->toEqual([
            SupportsHostedRedirect::class,
            SupportsWebhookVerification::class,
            SupportsRefund::class,
            SupportsStatusQuery::class,
        ]);
});

test('bkash gateway addon returns credential schema', function () {
    $addon = new BkashGatewayAddon;
    expect($addon->credentialSchema())
        ->toBeArray()
        ->toHaveKeys(['username', 'password', 'app_key', 'app_secret']);
});

test('bkash gateway addon returns default config', function () {
    $addon = new BkashGatewayAddon;
    expect($addon->defaultConfig())
        ->toBeArray()
        ->toHaveKeys(['sandbox_url', 'base_url']);
});
