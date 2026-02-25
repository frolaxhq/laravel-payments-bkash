<?php

use Frolax\Payment\Data\Credentials;
use Frolax\Payment\Exceptions\GatewayRequestFailedException;
use Frolax\PaymentBkash\BkashClient;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->credentials = new Credentials(
        gateway: 'bkash',
        profile: 'test',
        credentials: [
            'username' => 'test_user',
            'password' => 'test_pass',
            'app_key' => 'test_app_key',
            'app_secret' => 'test_app_secret',
        ],
    );
    $this->client = new BkashClient($this->credentials);
});

test('bkash client resolves live base url', function () {
    $liveCredentials = new Credentials(
        gateway: 'bkash',
        profile: 'live',
        credentials: [],
    );
    $client = new BkashClient($liveCredentials);

    // Reflect to check property
    $reflection = new ReflectionClass($client);
    $property = $reflection->getProperty('baseUrl');
    $property->setAccessible(true);

    expect($property->getValue($client))->toBe('https://tokenized.pay.bka.sh/v1.2.0-beta');
});

test('bkash client grant token throws exception on http failure', function () {
    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response('Server Error', 500),
    ]);

    $this->client->grantToken();
})->throws(GatewayRequestFailedException::class, 'Failed to grant bKash token: Server Error');

test('bkash client grant token throws exception when id_token is missing', function () {
    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response(['token_type' => 'Bearer']),
    ]);

    $this->client->grantToken();
})->throws(GatewayRequestFailedException::class, 'bKash token grant response missing id_token');

test('bkash client create payment throws exception on http failure', function () {
    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response(['id_token' => 'token']),
        '*/tokenized/checkout/create' => Http::response('Server Error', 500),
    ]);

    $this->client->createPayment('100', 'BDT', 'INV-1', 'https://cb', 'sale', '1');
})->throws(GatewayRequestFailedException::class, 'bKash create payment failed: Server Error');

test('bkash client create payment throws exception on failed status code', function () {
    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response(['id_token' => 'token']),
        '*/tokenized/checkout/create' => Http::response([
            'statusCode' => '2001',
            'statusMessage' => 'Invalid Request',
        ]),
    ]);

    $this->client->createPayment('100', 'BDT', 'INV-1', 'https://cb', 'sale', '1');
})->throws(GatewayRequestFailedException::class, 'Invalid Request');

test('bkash client execute payment throws exception on http failure', function () {
    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response(['id_token' => 'token']),
        '*/tokenized/checkout/execute' => Http::response('Server Error', 500),
    ]);

    $this->client->executePayment('P-1');
})->throws(GatewayRequestFailedException::class, 'bKash execute payment failed: Server Error');

test('bkash client query payment throws exception on http failure', function () {
    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response(['id_token' => 'token']),
        '*/tokenized/checkout/payment/status' => Http::response('Server Error', 500),
    ]);

    $this->client->queryPayment('P-1');
})->throws(GatewayRequestFailedException::class, 'bCash query payment failed: Server Error');

test('bkash client refund payment throws exception on http failure', function () {
    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response(['id_token' => 'token']),
        '*/tokenized/checkout/payment/refund' => Http::response('Server Error', 500),
    ]);

    $this->client->refundPayment('P-1', 'T-1', '100');
})->throws(GatewayRequestFailedException::class, 'bKash refund failed: Server Error');

test('bkash client search transaction successful', function () {
    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response(['id_token' => 'token']),
        '*/general/searchTransaction' => Http::response([
            'trxID' => 'T-1',
            'transactionStatus' => 'Completed',
        ]),
    ]);

    $result = $this->client->searchTransaction('T-1');
    expect($result)->toHaveKey('trxID', 'T-1');
});

test('bkash client search transaction throws exception on http failure', function () {
    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response(['id_token' => 'token']),
        '*/general/searchTransaction' => Http::response('Server Error', 500),
    ]);

    $this->client->searchTransaction('T-1');
})->throws(GatewayRequestFailedException::class, 'bKash search transaction failed: Server Error');
