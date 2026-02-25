<?php

use Frolax\Payment\Contracts\SupportsHostedRedirect;
use Frolax\Payment\Contracts\SupportsRefund;
use Frolax\Payment\Contracts\SupportsStatusQuery;
use Frolax\Payment\Contracts\SupportsWebhookVerification;
use Frolax\Payment\Data\Credentials;
use Frolax\Payment\Data\GatewayResult;
use Frolax\Payment\Data\Payload;
use Frolax\Payment\Data\RefundPayload;
use Frolax\Payment\Data\StatusPayload;
use Frolax\Payment\Enums\PaymentStatus;
use Frolax\PaymentBkash\BkashDriver;
use Frolax\PaymentBkash\BkashGatewayAddon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->driver = new BkashDriver;
    $this->addon = new BkashGatewayAddon;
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
});

test('bkash driver returns correct name', function () {
    expect($this->driver->name())->toBe('bkash');
});

test('bkash driver reports capabilities', function () {
    expect($this->addon->capabilities())
        ->toBeArray()
        ->toEqual([
            SupportsHostedRedirect::class,
            SupportsWebhookVerification::class,
            SupportsRefund::class,
            SupportsStatusQuery::class,
        ]);
});

test('bkash driver creates a payment and returns redirect url', function () {
    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response([
            'token_type' => 'Bearer',
            'id_token' => 'fake_id_token_value',
            'expires_in' => 3600,
            'refresh_token' => 'fake_refresh_token',
        ]),
        '*/tokenized/checkout/create' => Http::response([
            'statusCode' => '0000',
            'statusMessage' => 'Successful',
            'paymentID' => 'TR0011TEST1234567890',
            'bkashURL' => 'https://sandbox.payment.bkash.com/?paymentId=TR0011TEST1234567890&hash=test',
            'callbackURL' => 'https://example.com/callback',
            'successCallbackURL' => 'https://example.com/callback?paymentID=TR0011TEST1234567890&status=success',
            'failureCallbackURL' => 'https://example.com/callback?paymentID=TR0011TEST1234567890&status=failure',
            'cancelledCallbackURL' => 'https://example.com/callback?paymentID=TR0011TEST1234567890&status=cancel',
            'amount' => '500',
            'intent' => 'sale',
            'currency' => 'BDT',
            'transactionStatus' => 'Initiated',
            'merchantInvoiceNumber' => 'ORD-001',
        ]),
    ]);

    $payload = Payload::fromArray([
        'idempotency_key' => 'test-key-001',
        'order' => ['id' => 'ORD-001', 'description' => 'Test Order'],
        'money' => ['amount' => 500, 'currency' => 'BDT'],
        'urls' => ['return' => 'https://example.com/callback'],
    ]);

    $result = $this->driver->create($payload, $this->credentials);

    expect($result)
        ->toBeInstanceOf(GatewayResult::class)
        ->and($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->gatewayReference)->toBe('TR0011TEST1234567890')
        ->and($result->redirectUrl)->toStartWith('https://sandbox.payment.bkash.com/')
        ->and($result->requiresRedirect())->toBeTrue();
});

test('bkash driver verifies a successful payment callback', function () {
    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response([
            'token_type' => 'Bearer',
            'id_token' => 'fake_id_token_value',
            'expires_in' => 3600,
            'refresh_token' => 'fake_refresh_token',
        ]),
        '*/tokenized/checkout/execute' => Http::response([
            'statusCode' => '0000',
            'statusMessage' => 'Successful',
            'paymentID' => 'TR0011TEST1234567890',
            'payerReference' => '01770618575',
            'customerMsisdn' => '01770618575',
            'trxID' => '8H3201QFYM',
            'amount' => '500',
            'transactionStatus' => 'Completed',
            'paymentExecuteTime' => '2024-07-09T15:46:23:420 GMT+0600',
            'currency' => 'BDT',
            'intent' => 'sale',
            'merchantInvoiceNumber' => 'ORD-001',
        ]),
    ]);

    $request = Request::create('/callback', 'GET', [
        'paymentID' => 'TR0011TEST1234567890',
        'status' => 'success',
    ]);

    $result = $this->driver->verify($request, $this->credentials);

    expect($result)
        ->toBeInstanceOf(GatewayResult::class)
        ->and($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->gatewayReference)->toBe('8H3201QFYM')
        ->and($result->isSuccessful())->toBeTrue();
});

test('bkash driver handles a failed payment callback', function () {
    $request = Request::create('/callback', 'GET', [
        'paymentID' => 'TR0011TEST1234567890',
        'status' => 'failure',
    ]);

    $result = $this->driver->verify($request, $this->credentials);

    expect($result->status)->toBe(PaymentStatus::Failed)
        ->and($result->gatewayReference)->toBe('TR0011TEST1234567890');
});

test('bkash driver handles a cancelled payment callback', function () {
    $request = Request::create('/callback', 'GET', [
        'paymentID' => 'TR0011TEST1234567890',
        'status' => 'cancel',
    ]);

    $result = $this->driver->verify($request, $this->credentials);

    expect($result->status)->toBe(PaymentStatus::Cancelled)
        ->and($result->gatewayReference)->toBe('TR0011TEST1234567890');
});

test('bkash driver can query payment status', function () {
    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response([
            'token_type' => 'Bearer',
            'id_token' => 'fake_id_token_value',
            'expires_in' => 3600,
            'refresh_token' => 'fake_refresh_token',
        ]),
        '*/tokenized/checkout/payment/status' => Http::response([
            'statusCode' => '0000',
            'statusMessage' => 'Successful',
            'paymentID' => 'TR0011TEST1234567890',
            'mode' => '0011',
            'paymentCreateTime' => '2024-07-09T15:46:23:420 GMT+0600',
            'amount' => '500',
            'currency' => 'BDT',
            'intent' => 'sale',
            'merchantInvoice' => 'ORD-001',
            'transactionStatus' => 'Completed',
            'trxID' => '8H3201QFYM',
        ]),
    ]);

    $payload = new StatusPayload(
        paymentId: 'internal-id',
        gatewayReference: 'TR0011TEST1234567890',
    );

    $result = $this->driver->status($payload, $this->credentials);

    expect($result->status)->toBe(PaymentStatus::Completed)
        ->and($result->gatewayReference)->toBe('8H3201QFYM');
});

test('bkash driver can process a refund', function () {
    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response([
            'token_type' => 'Bearer',
            'id_token' => 'fake_id_token_value',
            'expires_in' => 3600,
            'refresh_token' => 'fake_refresh_token',
        ]),
        '*/tokenized/checkout/payment/refund' => Http::response([
            'statusCode' => '0000',
            'statusMessage' => 'Successful',
            'originalTrxID' => '8H3201QFYM',
            'refundTrxID' => 'RF3201ABCD',
            'transactionStatus' => 'Completed',
            'amount' => '500',
            'currency' => 'BDT',
            'completedTime' => '2024-07-10T10:00:00:000 GMT+0600',
        ]),
    ]);

    $payload = new RefundPayload(
        paymentId: '8H3201QFYM',
        money: new \Frolax\Payment\Data\Money(500, 'BDT'),
        reason: 'Customer requested refund',
        extra: [
            'paymentID' => 'TR0011TEST1234567890',
            'trxID' => '8H3201QFYM',
        ],
    );

    $result = $this->driver->refund($payload, $this->credentials);

    expect($result->status)->toBe(PaymentStatus::Refunded)
        ->and($result->gatewayReference)->toBe('RF3201ABCD');
});

test('bkash driver parses webhook event type from SNS notification', function () {
    $snsPayload = [
        'Type' => 'Notification',
        'MessageId' => '20d48143-6af4-571d-b7cb-d211e6a2ac69',
        'TopicArn' => 'arn:aws:sns:ap-southeast-1:354285753755:bpt_01823072645',
        'Message' => json_encode([
            'dateTime' => '20180419122246',
            'debitMSISDN' => '8801700000001',
            'creditOrganizationName' => 'Org 01',
            'creditShortCode' => '01929918***',
            'trxID' => '4J420ANOXC',
            'transactionStatus' => 'Completed',
            'transactionType' => '1003',
            'amount' => '100',
            'currency' => 'BDT',
            'merchantInvoiceNumber' => 'orderId1233',
        ]),
        'Timestamp' => '2018-04-19T12:22:46.236Z',
        'SignatureVersion' => '1',
        'Signature' => 'test_signature',
        'SigningCertURL' => 'https://sns.ap-southeast-1.amazonaws.com/SimpleNotificationService-test.pem',
    ];

    $request = Request::create('/webhook', 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
    ], json_encode($snsPayload));

    expect($this->driver->parseWebhookEventType($request))->toBe('1003')
        ->and($this->driver->parseWebhookGatewayReference($request))->toBe('4J420ANOXC');
});
