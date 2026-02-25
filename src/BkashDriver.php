<?php

declare(strict_types=1);

namespace Frolax\PaymentBkash;

use Frolax\Payment\Contracts\GatewayDriverContract;
use Frolax\Payment\Contracts\SupportsHostedRedirect;
use Frolax\Payment\Contracts\SupportsRefund;
use Frolax\Payment\Contracts\SupportsStatusQuery;
use Frolax\Payment\Contracts\SupportsWebhookVerification;
use Frolax\Payment\Data\Credentials;
use Frolax\Payment\Data\GatewayResult;
use Frolax\Payment\Data\Money;
use Frolax\Payment\Data\Payload;
use Frolax\Payment\Data\RefundPayload;
use Frolax\Payment\Data\StatusPayload;
use Frolax\Payment\Data\WebhookData;
use Frolax\Payment\Enums\PaymentStatus;
use Frolax\Payment\Enums\WebhookEventType;
use Illuminate\Http\Request;

class BkashDriver implements GatewayDriverContract, SupportsHostedRedirect, SupportsRefund, SupportsStatusQuery, SupportsWebhookVerification
{
    protected ?Credentials $credentials = null;

    public function name(): string
    {
        return 'bkash';
    }

    public function setCredentials(Credentials $credentials): static
    {
        $this->credentials = $credentials;

        return $this;
    }

    /**
     * Create a payment via the bKash Checkout (URL) flow.
     *
     * 1. Grant token
     * 2. Create payment → returns bkashURL for customer redirect
     */
    public function create(Payload $payload, Credentials $credentials): GatewayResult
    {
        $client = $this->makeClient($credentials);

        $callbackUrl = $payload->urls?->return
            ?? config('payments.gateways.bkash.callback_url', url('/payments/bkash/callback'));

        $data = $client->createPayment(
            amount: (string) $payload->money->amount,
            currency: $payload->money->currency,
            merchantInvoiceNumber: $payload->order->id,
            callbackURL: $callbackUrl,
            intent: 'sale',
            payerReference: $payload->customer?->phone,
        );

        return new GatewayResult(
            status: PaymentStatus::Pending,
            gatewayReference: $data['paymentID'] ?? null,
            redirectUrl: $data['bkashURL'] ?? null,
            gatewayResponse: $data,
        );
    }

    /**
     * Verify a payment from the bKash callback/return.
     *
     * bKash redirects back with query params: paymentID, status (success/failure/cancel).
     * On success, we call Execute Payment to finalize.
     */
    public function verify(Request $request, Credentials $credentials): GatewayResult
    {
        $paymentID = $request->query('paymentID');
        $status = $request->query('status');

        // Handle failure or cancel callbacks
        if ($status !== 'success' || ! $paymentID) {
            return new GatewayResult(
                status: $status === 'cancel' ? PaymentStatus::Cancelled : PaymentStatus::Failed,
                gatewayReference: $paymentID,
                gatewayResponse: $request->query(),
                errorMessage: "bKash payment {$status}",
            );
        }

        // Execute the payment to finalize it
        $client = $this->makeClient($credentials);
        $data = $client->executePayment($paymentID);

        return new GatewayResult(
            status: $this->mapTransactionStatus($data['transactionStatus'] ?? null),
            gatewayReference: $data['trxID'] ?? $paymentID,
            gatewayResponse: $data,
        );
    }

    public function getRedirectUrl(GatewayResult $result): ?string
    {
        return $result->redirectUrl;
    }

    /**
     * Verify webhook signature.
     *
     * bKash uses AWS SNS for webhooks. The SNS message includes a Signature
     * field that can be validated against the SigningCertURL.
     */
    public function verifyWebhookSignature(Request $request, Credentials $credentials): bool
    {
        $payload = $request->json()->all();

        // Validate SNS message structure
        if (empty($payload['Signature']) || empty($payload['SigningCertURL'])) {
            return false;
        }

        // Ensure the signing cert comes from amazonaws.com
        $certUrl = $payload['SigningCertURL'];
        $parsedUrl = parse_url($certUrl);
        if (! isset($parsedUrl['host']) || ! str_ends_with($parsedUrl['host'], '.amazonaws.com')) {
            return false;
        }

        // For SubscriptionConfirmation messages, auto-confirm by visiting SubscribeURL
        if (($payload['Type'] ?? '') === 'SubscriptionConfirmation' && ! empty($payload['SubscribeURL'])) {
            file_get_contents($payload['SubscribeURL']);

            return true;
        }

        // Build the string to sign for SNS Notification validation
        // See: https://docs.aws.amazon.com/sns/latest/dg/sns-verify-signature-of-message.html
        $stringToSign = $this->buildSnsStringToSign($payload);

        try {
            $response = \Illuminate\Support\Facades\Http::timeout(10)->get($certUrl);
            if ($response->failed()) {
                return false;
            }
            $certificate = $response->body();
        } catch (\Exception $e) {
            return false;
        }

        $signature = base64_decode($payload['Signature']);

        return openssl_verify($stringToSign, $signature, $certificate, OPENSSL_ALGO_SHA1) === 1;
    }

    /**
     * Parse the webhook event type from the SNS notification payload.
     */
    public function parseWebhookEventType(Request $request): ?string
    {
        $message = $this->extractSnsMessage($request);

        if (! $message) {
            return null;
        }

        // Use transactionType as event type — it identifies payment channel
        return $message['transactionType'] ?? $message['transactionStatus'] ?? null;
    }

    /**
     * Parse the gateway reference (trxID) from the SNS notification payload.
     */
    public function parseWebhookGatewayReference(Request $request): ?string
    {
        $message = $this->extractSnsMessage($request);

        return $message['trxID'] ?? null;
    }

    /**
     * Parse the webhook request into a canonical WebhookData DTO.
     */
    public function parseWebhookData(Request $request): WebhookData
    {
        $message = $this->extractSnsMessage($request);

        if (! $message) {
            return new WebhookData(
                canonicalEvent: WebhookEventType::Unknown,
                gateway: 'bkash',
                rawPayload: $request->all(),
            );
        }

        $transactionStatus = $message['transactionStatus'] ?? null;
        $transactionType = $message['transactionType'] ?? null;

        $canonicalEvent = match ($transactionStatus) {
            'Completed' => WebhookEventType::PaymentCompleted,
            'Initiated' => WebhookEventType::PaymentPending,
            'Authorized' => WebhookEventType::PaymentPending,
            'Cancelled' => WebhookEventType::PaymentFailed,
            default => WebhookEventType::Unknown,
        };

        $amount = null;
        if (isset($message['amount'])) {
            $amount = new Money(
                amount: (float) $message['amount'],
                currency: $message['currency'] ?? 'BDT',
            );
        }

        return new WebhookData(
            canonicalEvent: $canonicalEvent,
            gateway: 'bkash',
            gatewayEventType: $transactionType ?? $transactionStatus,
            gatewayReference: $message['trxID'] ?? null,
            paymentId: $message['paymentID'] ?? null,
            customerId: $message['customerMsisdn'] ?? null,
            amount: $amount,
            paymentStatus: $this->mapTransactionStatus($transactionStatus),
            metadata: array_filter([
                'merchantInvoiceNumber' => $message['merchantInvoiceNumber'] ?? null,
                'payerReference' => $message['payerReference'] ?? null,
            ]),
            rawPayload: $request->all(),
        );
    }

    /**
     * Process a refund via bKash API.
     */
    public function refund(
        RefundPayload $payload,
        Credentials $credentials,
    ): GatewayResult {
        $client = $this->makeClient($credentials);

        // The paymentID and trxID are expected in either the extra or metadata
        $paymentID = $payload->extra['paymentID'] ?? $payload->extra['payment_id'] ?? '';
        $trxID = $payload->extra['trxID'] ?? $payload->extra['trx_id'] ?? $payload->paymentId;

        $data = $client->refundPayment(
            paymentID: $paymentID,
            trxID: $trxID,
            amount: (string) $payload->money->amount,
            reason: $payload->reason ?? '',
        );

        $refundTrxID = $data['refundTrxID'] ?? null;
        $transactionStatus = $data['transactionStatus'] ?? null;

        return new GatewayResult(
            status: $transactionStatus === 'Completed' ? PaymentStatus::Refunded : PaymentStatus::Failed,
            gatewayReference: $refundTrxID,
            gatewayResponse: $data,
            errorMessage: $transactionStatus !== 'Completed' ? ($data['statusMessage'] ?? null) : null,
            errorCode: $transactionStatus !== 'Completed' ? ($data['statusCode'] ?? null) : null,
        );
    }

    /**
     * Query the current status of a payment.
     */
    public function status(StatusPayload $payload, Credentials $credentials): GatewayResult
    {
        $client = $this->makeClient($credentials);

        $data = $client->queryPayment($payload->gatewayReference ?? $payload->paymentId);

        return new GatewayResult(
            status: $this->mapTransactionStatus($data['transactionStatus'] ?? null),
            gatewayReference: $data['trxID'] ?? $data['paymentID'] ?? null,
            gatewayResponse: $data,
        );
    }

    /**
     * Map bKash transaction status to PaymentStatus enum.
     */
    protected function mapTransactionStatus(?string $transactionStatus): PaymentStatus
    {
        return match ($transactionStatus) {
            'Completed' => PaymentStatus::Completed,
            'Initiated' => PaymentStatus::Pending,
            'Authorized' => PaymentStatus::Processing,
            'Cancelled' => PaymentStatus::Cancelled,
            default => PaymentStatus::Failed,
        };
    }

    /**
     * Create a BkashClient instance for the given credentials.
     */
    protected function makeClient(Credentials $credentials): BkashClient
    {
        return new BkashClient($credentials);
    }

    /**
     * Extract the SNS Message field (JSON-decoded) from the webhook request.
     */
    protected function extractSnsMessage(Request $request): ?array
    {
        $payload = $request->json()->all();
        $message = $payload['Message'] ?? null;

        if (is_string($message)) {
            $decoded = json_decode($message, true);

            return is_array($decoded) ? $decoded : null;
        }

        return is_array($message) ? $message : null;
    }

    /**
     * Build the string to sign for AWS SNS signature verification.
     *
     * @see https://docs.aws.amazon.com/sns/latest/dg/sns-verify-signature-of-message.html
     */
    protected function buildSnsStringToSign(array $payload): string
    {
        $type = $payload['Type'] ?? '';

        if ($type === 'Notification') {
            $fields = ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'];
        } else {
            $fields = ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];
        }

        $stringToSign = '';

        foreach ($fields as $field) {
            if (isset($payload[$field])) {
                $stringToSign .= "{$field}\n{$payload[$field]}\n";
            }
        }

        return $stringToSign;
    }
}
