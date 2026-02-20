# bKash Payment Gateway

bKash payment gateway driver for `frolaxhq/laravel-payments` using the **Tokenized Checkout (URL-based)** API.

## Overview

- **Gateway Key:** `bkash`
- **Capabilities:** redirect, webhook, refund, status_query
- **Profiles:** test (sandbox), live (production)
- **API Version:** v1.2.0-beta

## Payment Flow

```
1. Customer clicks "Pay with bKash"
2. Driver calls Grant Token → Create Payment API
3. Customer is redirected to bkashURL (bKash hosted page)
4. Customer enters wallet number, OTP, and PIN
5. bKash redirects back to callbackURL with ?paymentID=X&status=success
6. Driver calls Execute Payment to finalize → trxID is returned
```

## Installation

```bash
composer require frolaxhq/payment-bkash
```

The service provider is auto-discovered via Laravel's package discovery.

## Configuration

### Environment Variables

```dotenv
# Sandbox (Test)
BKASH_TEST_USERNAME=your_sandbox_username
BKASH_TEST_PASSWORD=your_sandbox_password
BKASH_TEST_APP_KEY=your_sandbox_app_key
BKASH_TEST_APP_SECRET=your_sandbox_app_secret

# Production (Live)
BKASH_LIVE_USERNAME=your_live_username
BKASH_LIVE_PASSWORD=your_live_password
BKASH_LIVE_APP_KEY=your_live_app_key
BKASH_LIVE_APP_SECRET=your_live_app_secret

# Optional: Override base URLs
BKASH_SANDBOX_URL=https://tokenized.sandbox.bka.sh/v1.2.0-beta
BKASH_BASE_URL=https://tokenized.pay.bka.sh/v1.2.0-beta

# Optional: Default callback URL (fallback when urls.return is not provided)
BKASH_CALLBACK_URL=https://yourdomain.com/payments/bkash/callback
```

### Credentials

| Key | Required | Description |
|-----|----------|-------------|
| `username` | ✅ | bKash merchant username |
| `password` | ✅ | bKash merchant password |
| `app_key` | ✅ | Application key from bKash |
| `app_secret` | ✅ | Application secret from bKash |

## Usage

### Create a Payment

```php
use Frolax\Payment\Facades\Payment;

$result = Payment::gateway('bkash')->create([
    'order' => ['id' => 'INV-001', 'description' => 'Monthly subscription'],
    'money' => ['amount' => 500, 'currency' => 'BDT'],
    'urls' => ['return' => 'https://yourdomain.com/payments/bkash/callback'],
    'customer' => ['phone' => '01XXXXXXXXX'], // Pre-fills wallet number
]);

// Redirect the customer to bKash
if ($result->requiresRedirect()) {
    return redirect($result->redirectUrl);
}
```

### Verify on Callback

```php
// In your callback route handler
$result = Payment::gateway('bkash')->verify($request);

if ($result->isSuccessful()) {
    // Payment completed — $result->gatewayReference is the trxID
}
```

### Query Payment Status

```php
$result = Payment::gateway('bkash')->status([
    'payment_id' => 'internal-id',
    'gateway_reference' => 'TR0011...', // bKash paymentID
]);
```

### Refund

```php
use Frolax\Payment\RefundManager;

$result = app(RefundManager::class)->gateway('bkash')->refund([
    'payment_id' => '8H3201QFYM', // trxID
    'money' => ['amount' => 500, 'currency' => 'BDT'],
    'reason' => 'Customer requested',
    'extra' => [
        'paymentID' => 'TR0011...', // bKash paymentID
        'trxID' => '8H3201QFYM',   // bKash transaction ID
    ],
]);
```

## Webhooks

bKash uses **AWS SNS** (Simple Notification Service) for real-time payment notifications. The driver includes SNS signature verification.

### Setup

1. Share your webhook listener URL with bKash technical support during onboarding
2. The driver will auto-confirm SNS subscription requests
3. Payment notifications include `trxID`, `transactionStatus`, `amount`, and `merchantInvoiceNumber`

### Webhook Payload

The `Message` field in the SNS notification contains:

```json
{
    "dateTime": "20180419122246",
    "debitMSISDN": "8801700000001",
    "trxID": "4J420ANOXC",
    "transactionStatus": "Completed",
    "transactionType": "1003",
    "amount": "100",
    "currency": "BDT",
    "merchantInvoiceNumber": "orderId1233"
}
```

## API Reference

| bKash API | Endpoint | Used By |
|-----------|----------|---------|
| Grant Token | `POST /tokenized/checkout/token/grant` | All operations (auto) |
| Create Payment | `POST /tokenized/checkout/create` | `create()` |
| Execute Payment | `POST /tokenized/checkout/execute` | `verify()` |
| Query Payment | `POST /tokenized/checkout/payment/status` | `status()` |
| Refund | `POST /tokenized/checkout/payment/refund` | `refund()` |
| Search Transaction | `POST /tokenized/checkout/general/searchTransaction` | Available via `BkashClient` |

For full API documentation, visit [developer.bka.sh](https://developer.bka.sh/).
