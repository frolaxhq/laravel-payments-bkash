<?php

declare(strict_types=1);

namespace Frolax\PaymentBkash;

use Frolax\Payment\DTOs\CredentialsDTO;
use Frolax\Payment\Exceptions\GatewayRequestFailedException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class BkashClient
{
    protected string $baseUrl;

    protected string $appKey;

    protected ?string $idToken = null;

    public function __construct(
        protected CredentialsDTO $credentials,
    ) {
        $this->baseUrl = $this->resolveBaseUrl($credentials->profile);
        $this->appKey = $credentials->get('app_key', '');
    }

    /**
     * Resolve the base URL based on the credential profile.
     */
    protected function resolveBaseUrl(string $profile): string
    {
        return match ($profile) {
            'live', 'production' => config('payments.gateways.bkash.base_url', 'https://tokenized.pay.bka.sh/v1.2.0-beta'),
            default => config('payments.gateways.bkash.sandbox_url', 'https://tokenized.sandbox.bka.sh/v1.2.0-beta'),
        };
    }

    /**
     * Grant an access token from bKash.
     *
     * @throws GatewayRequestFailedException|ConnectionException
     */
    public function grantToken(): string
    {
        $response = Http::asJson()
            ->acceptJson()
            ->withHeaders([
                'username' => $this->credentials->get('username'),
                'password' => $this->credentials->get('password'),
            ])
            ->timeout(30)
            ->post("$this->baseUrl/tokenized/checkout/token/grant", [
                'app_key' => $this->credentials->get('app_key'),
                'app_secret' => $this->credentials->get('app_secret'),
            ]);

        if ($response->failed()) {
            throw new GatewayRequestFailedException(
                gateway: 'bkash',
                message: 'Failed to grant bKash token: '.$response->body(),
                response: $response->json() ?? [],
            );
        }

        $data = $response->json();

        $this->idToken = $data['id_token'] ?? null;

        if (! $this->idToken) {
            throw new GatewayRequestFailedException(
                gateway: 'bkash',
                message: 'bKash token grant response missing id_token',
                response: $data ?? [],
            );
        }

        return $this->idToken;
    }

    /**
     * Create a payment via the Checkout (URL) flow.
     *
     * @return array The full API response
     *
     * @throws GatewayRequestFailedException|ConnectionException
     */
    public function createPayment(
        string $amount,
        string $currency,
        string $merchantInvoiceNumber,
        string $callbackURL,
        string $intent = 'sale',
        ?string $payerReference = null,
    ): array {
        $this->ensureAuthenticated();

        $response = $this->authenticatedRequest()
            ->post("$this->baseUrl/tokenized/checkout/create", [
                'mode' => '0011',
                'payerReference' => $payerReference ?? '1',
                'callbackURL' => $callbackURL,
                'amount' => $amount,
                'currency' => $currency,
                'intent' => $intent,
                'merchantInvoiceNumber' => $merchantInvoiceNumber,
            ]);

        if ($response->failed()) {
            throw new GatewayRequestFailedException(
                gateway: 'bkash',
                message: 'bKash create payment failed: '.$response->body(),
                response: $response->json() ?? [],
            );
        }

        $data = $response->json();

        if (($data['statusCode'] ?? '') !== '0000') {
            throw new GatewayRequestFailedException(
                gateway: 'bkash',
                message: $data['statusMessage'] ?? 'Unknown bKash error',
                response: $data,
            );
        }

        return $data;
    }

    /**
     * Execute (finalize) a payment after customer completes the bKash flow.
     *
     * @return array The full API response
     *
     * @throws GatewayRequestFailedException|ConnectionException
     */
    public function executePayment(string $paymentID): array
    {
        $this->ensureAuthenticated();

        $response = $this->authenticatedRequest()
            ->post("$this->baseUrl/tokenized/checkout/execute", [
                'paymentID' => $paymentID,
            ]);

        if ($response->failed()) {
            throw new GatewayRequestFailedException(
                gateway: 'bkash',
                message: 'bKash execute payment failed: '.$response->body(),
                response: $response->json() ?? [],
            );
        }

        return $response->json();
    }

    /**
     * Query payment status by paymentID.
     *
     * @return array The full API response
     *
     * @throws GatewayRequestFailedException|ConnectionException
     */
    public function queryPayment(string $paymentID): array
    {
        $this->ensureAuthenticated();

        $response = $this->authenticatedRequest()
            ->post("$this->baseUrl/tokenized/checkout/payment/status", [
                'paymentID' => $paymentID,
            ]);

        if ($response->failed()) {
            throw new GatewayRequestFailedException(
                gateway: 'bkash',
                message: 'bCash query payment failed: '.$response->body(),
                response: $response->json() ?? [],
            );
        }

        return $response->json();
    }

    /**
     * Refund a completed payment.
     *
     * @return array The full API response
     *
     * @throws GatewayRequestFailedException|ConnectionException
     */
    public function refundPayment(
        string $paymentID,
        string $trxID,
        string $amount,
        string $reason = '',
        string $sku = 'payment',
    ): array {
        $this->ensureAuthenticated();

        $response = $this->authenticatedRequest()
            ->post("$this->baseUrl/tokenized/checkout/payment/refund", [
                'paymentID' => $paymentID,
                'trxID' => $trxID,
                'amount' => $amount,
                'reason' => $reason,
                'sku' => $sku,
            ]);

        if ($response->failed()) {
            throw new GatewayRequestFailedException(
                gateway: 'bkash',
                message: 'bKash refund failed: '.$response->body(),
                response: $response->json() ?? [],
            );
        }

        return $response->json();
    }

    /**
     * Search a transaction by trxID.
     *
     * @return array The full API response
     *
     * @throws GatewayRequestFailedException|ConnectionException
     */
    public function searchTransaction(string $trxID): array
    {
        $this->ensureAuthenticated();

        $response = $this->authenticatedRequest()
            ->post("$this->baseUrl/tokenized/checkout/general/searchTransaction", [
                'trxID' => $trxID,
            ]);

        if ($response->failed()) {
            throw new GatewayRequestFailedException(
                gateway: 'bkash',
                message: 'bKash search transaction failed: '.$response->body(),
                response: $response->json() ?? [],
            );
        }

        return $response->json();
    }

    /**
     * Build an authenticated request with bKash headers.
     */
    protected function authenticatedRequest(): PendingRequest
    {
        return Http::asJson()
            ->acceptJson()
            ->withHeaders([
                'Authorization' => $this->idToken,
                'X-APP-Key' => $this->appKey,
            ])
            ->timeout(30);
    }

    /**
     * Ensure we have a valid token, otherwise grant one.
     *
     * @throws GatewayRequestFailedException|ConnectionException
     */
    protected function ensureAuthenticated(): void
    {
        if ($this->idToken === null) {
            $this->grantToken();
        }
    }
}
