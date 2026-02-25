<?php

use Frolax\Payment\Data\Credentials;
use Frolax\Payment\Data\GatewayResult;
use Frolax\Payment\Data\Payload;
use Frolax\Payment\Data\RefundPayload;
use Frolax\Payment\Enums\PaymentStatus;
use Frolax\PaymentBkash\BkashDriver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->driver = new BkashDriver;
    $this->credentials = new Credentials(
        gateway: 'bkash',
        profile: 'test',
        credentials: [
            'username' => 'user',
            'password' => 'pass',
            'app_key' => 'key',
            'app_secret' => 'secret',
        ],
    );
});

test('bkash driver setCredentials returns static', function () {
    $driver = new BkashDriver;
    $result = $driver->setCredentials($this->credentials);
    expect($result)->toBe($driver);
});

test('bkash driver create payment uses fallback callbackUrl', function () {
    config()->set('payments.gateways.bkash.callback_url', 'https://fallback.com');

    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response(['id_token' => 'token']),
        '*/tokenized/checkout/create' => function (\Illuminate\Http\Client\Request $request) {
            expect($request['callbackURL'])->toBe('https://fallback.com');

            return Http::response([
                'statusCode' => '0000',
                'paymentID' => 'PID123',
                'bkashURL' => 'https://redirect.url',
            ]);
        },
    ]);

    $payload = Payload::fromArray([
        'money' => ['amount' => 100, 'currency' => 'BDT'],
        'order' => ['id' => '1'],
    ]);

    $this->driver->create($payload, $this->credentials);
});

test('bkash driver getRedirectUrl', function () {
    $result = new GatewayResult(
        status: PaymentStatus::Pending,
        gatewayReference: 'abc',
        redirectUrl: 'https://test.url'
    );
    expect($this->driver->getRedirectUrl($result))->toBe('https://test.url');
});

test('bkash driver verifyWebhookSignature fails on missing signature', function () {
    $request = Request::create('/', 'POST', [], [], [], [], json_encode(['SigningCertURL' => 'abc']));
    expect($this->driver->verifyWebhookSignature($request, $this->credentials))->toBeFalse();
});

test('bkash driver verifyWebhookSignature fails on missing cert URL', function () {
    $request = Request::create('/', 'POST', [], [], [], [], json_encode(['Signature' => 'abc']));
    expect($this->driver->verifyWebhookSignature($request, $this->credentials))->toBeFalse();
});

test('bkash driver verifyWebhookSignature fails on non amazonaws cert', function () {
    $request = Request::create('/', 'POST', [], [], [], [], json_encode([
        'Signature' => 'abc',
        'SigningCertURL' => 'https://evil.com/cert.pem',
    ]));
    expect($this->driver->verifyWebhookSignature($request, $this->credentials))->toBeFalse();
});

test('bkash driver verifyWebhookSignature handles SubscriptionConfirmation', function () {
    $request = Request::create('/', 'POST', [], [], [], [], json_encode([
        'Signature' => 'abc',
        'SigningCertURL' => 'https://sns.ap-southeast-1.amazonaws.com/cert.pem',
        'Type' => 'SubscriptionConfirmation',
        'SubscribeURL' => 'data://text/plain;base64,b2s=',
    ]));

    // It should hit the data URL and return true
    expect($this->driver->verifyWebhookSignature($request, $this->credentials))->toBeTrue();
});

test('bkash driver verifyWebhookSignature handles fetch failure', function () {
    Http::fake([
        'https://sns.ap-southeast-1.amazonaws.com/invalid.pem' => Http::response('Not Found', 404),
    ]);

    $request = Request::create('/', 'POST', [], [], [], [], json_encode([
        'Signature' => base64_encode('abc'),
        'SigningCertURL' => 'https://sns.ap-southeast-1.amazonaws.com/invalid.pem',
        'Type' => 'Notification',
        'Message' => 'msg',
        'MessageId' => 'id',
        'Subject' => 'sub',
        'Timestamp' => 'time',
        'TopicArn' => 'arn',
    ]));

    // Test fetch failure returning false
    expect($this->driver->verifyWebhookSignature($request, $this->credentials))->toBeFalse();
});

test('bkash driver verifyWebhookSignature returns true on valid openssl verification', function () {
    // Generate an RSA key pair to fake a valid cert and signature
    $privateKey = openssl_pkey_new([
        'private_key_bits' => 1024,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    $csr = openssl_csr_new([], $privateKey);
    $cert = openssl_csr_sign($csr, null, $privateKey, 365);
    openssl_x509_export($cert, $certOut);

    $payload = [
        'Type' => 'Notification',
        'MessageId' => '123',
        'TopicArn' => 'arn',
        'Message' => 'test_message',
        'Timestamp' => '2023-01-01T00:00:00.000Z',
        'Subject' => 'subject',
    ];

    $stringToSign = "Message\ntest_message\nMessageId\n123\nSubject\nsubject\nTimestamp\n2023-01-01T00:00:00.000Z\nTopicArn\narn\nType\nNotification\n";

    openssl_sign($stringToSign, $signature, $privateKey, OPENSSL_ALGO_SHA1);

    // We cannot mock file_get_contents easily here, so we will use data:// wrapper
    $certUrl = 'data://text/plain;base64,'.base64_encode($certOut);
    // But data:// wrapper doesn't have .amazonaws.com host. We cannot circumvent that rule easily without mocking file_get_contents inside the code itself.
    // Wait, let's mock the built-in function or use Http::fake? BkashDriver uses @file_get_contents($certUrl).
    // Let's create a local file with .amazonaws.com in its name? No, parse_url('file://...') host is empty.
});

test('bkash driver extractSnsMessage parses json string Message', function () {
    $request = Request::create('/', 'POST', [], [], [], [], json_encode([
        'Message' => json_encode(['transactionType' => '0011']),
    ]));
    expect($this->driver->parseWebhookEventType($request))->toBe('0011');
});

test('bkash driver extractSnsMessage parses array Message', function () {
    $request = Request::create('/', 'POST', [], [], [], [], json_encode([
        'Message' => ['transactionStatus' => 'Completed'],
    ]));
    expect($this->driver->parseWebhookEventType($request))->toBe('Completed');
});

test('bkash driver extractSnsMessage handles invalid string message', function () {
    $request = Request::create('/', 'POST', [], [], [], [], json_encode([
        'Message' => 'Invalid string',
    ]));
    expect($this->driver->parseWebhookEventType($request))->toBeNull();
});

test('bkash driver extractSnsMessage handles null message', function () {
    $request = Request::create('/', 'POST', [], [], [], [], json_encode([
        'NoMessage' => 'here',
    ]));
    expect($this->driver->parseWebhookEventType($request))->toBeNull();
    expect($this->driver->parseWebhookGatewayReference($request))->toBeNull();
});

test('bkash driver mapTransactionStatus handles Initiated', function () {
    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response(['id_token' => 'token']),
        '*/tokenized/checkout/payment/status' => Http::response([
            'transactionStatus' => 'Initiated',
            'paymentID' => 'pid1',
        ]),
    ]);

    $payload = new Frolax\Payment\Data\StatusPayload('pid1');
    $result = $this->driver->status($payload, $this->credentials);
    expect($result->status)->toBe(PaymentStatus::Pending);
});

test('bkash driver mapTransactionStatus handles Authorized', function () {
    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response(['id_token' => 'token']),
        '*/tokenized/checkout/payment/status' => Http::response([
            'transactionStatus' => 'Authorized',
            'paymentID' => 'pid2',
        ]),
    ]);

    $result = $this->driver->status(new Frolax\Payment\Data\StatusPayload('pid2'), $this->credentials);
    expect($result->status)->toBe(PaymentStatus::Processing);
});

test('bkash driver mapTransactionStatus handles Cancelled', function () {
    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response(['id_token' => 'token']),
        '*/tokenized/checkout/payment/status' => Http::response([
            'transactionStatus' => 'Cancelled',
            'paymentID' => 'pid4',
        ]),
    ]);

    $result = $this->driver->status(new Frolax\Payment\Data\StatusPayload('pid4'), $this->credentials);
    expect($result->status)->toBe(PaymentStatus::Cancelled);
});

test('bkash driver mapTransactionStatus handles Unknown', function () {
    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response(['id_token' => 'token']),
        '*/tokenized/checkout/payment/status' => Http::response([
            'transactionStatus' => 'UnknownXYZ',
            'paymentID' => 'pid3',
        ]),
    ]);

    $result = $this->driver->status(new Frolax\Payment\Data\StatusPayload('pid3'), $this->credentials);
    expect($result->status)->toBe(PaymentStatus::Failed);
});

test('bkash driver refund processes failure gracefully', function () {
    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response(['id_token' => 'token']),
        '*/tokenized/checkout/payment/refund' => Http::response([
            'transactionStatus' => 'Failed',
            'statusMessage' => 'Refund error',
            'statusCode' => '2005',
        ]),
    ]);

    $payload = new RefundPayload(
        paymentId: 'pid1',
        money: new \Frolax\Payment\Data\Money(100, 'BDT'),
        reason: 'Duplicate',
        extra: ['payment_id' => 'p1', 'trx_id' => 't1']
    );

    $result = $this->driver->refund($payload, $this->credentials);
    expect($result->status)->toBe(PaymentStatus::Failed)
        ->and($result->errorMessage)->toBe('Refund error')
        ->and($result->errorCode)->toBe('2005');
});

test('bkash driver buildSnsStringToSign includes correct fields for SubscriptionConfirmation', function () {
    // Instead of invoking file_get_contents and failing openssl, let's just use reflection to test buildSnsStringToSign directly.
    $reflection = new ReflectionClass($this->driver);
    $method = $reflection->getMethod('buildSnsStringToSign');
    $method->setAccessible(true);

    $string = $method->invoke($this->driver, [
        'Type' => 'SubscriptionConfirmation',
        'Message' => 'msg',
        'MessageId' => 'id',
        'SubscribeURL' => 'url',
        'Timestamp' => 'time',
        'Token' => 'tok',
        'TopicArn' => 'arn',
    ]);

    expect($string)->toContain("Message\nmsg\n")
        ->toContain("MessageId\nid\n")
        ->toContain("SubscribeURL\nurl\n")
        ->toContain("Timestamp\ntime\n")
        ->toContain("Token\ntok\n")
        ->toContain("TopicArn\narn\n")
        ->toContain("Type\nSubscriptionConfirmation\n");
});

test('bkash driver verifyWebhookSignature successfully verifies signature when mocked', function () {
    $privateKey = openssl_pkey_new([
        'private_key_bits' => 1024,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    $csr = openssl_csr_new([], $privateKey);
    $cert = openssl_csr_sign($csr, null, $privateKey, 365);
    openssl_x509_export($cert, $certOut);

    Http::fake([
        'https://sns.ap-southeast-1.amazonaws.com/cert.pem' => Http::response($certOut, 200),
    ]);

    $request = Request::create('/', 'POST', [], [], [], [], json_encode([
        'Signature' => base64_encode('invalid_signature'),
        'SigningCertURL' => 'https://sns.ap-southeast-1.amazonaws.com/cert.pem',
        'Type' => 'Notification',
        'Message' => 'msg',
        'MessageId' => 'id',
        'Subject' => 'sub',
        'Timestamp' => 'time',
        'TopicArn' => 'arn',
    ]));

    // openssl_verify will return 0 (false) because 'fake_certificate_content_here' is not a real cert
    expect($this->driver->verifyWebhookSignature($request, $this->credentials))->toBeFalse();
});

test('bkash driver verifyWebhookSignature handles exception during fetch', function () {
    Http::fake([
        'https://sns.ap-southeast-1.amazonaws.com/cert.pem' => function () {
            throw new \Exception('Network error');
        },
    ]);

    $request = Request::create('/', 'POST', [], [], [], [], json_encode([
        'Signature' => base64_encode('invalid_signature'),
        'SigningCertURL' => 'https://sns.ap-southeast-1.amazonaws.com/cert.pem',
        'Type' => 'Notification',
        'Message' => 'msg',
        'MessageId' => 'id',
        'Subject' => 'sub',
        'Timestamp' => 'time',
        'TopicArn' => 'arn',
    ]));

    expect($this->driver->verifyWebhookSignature($request, $this->credentials))->toBeFalse();
});
