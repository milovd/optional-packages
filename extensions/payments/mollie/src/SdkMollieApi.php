<?php

declare(strict_types=1);

namespace Agovena\Extensions\Mollie;

use BackedEnum;
use GuzzleHttp\ClientInterface;
use Mollie\Api\Exceptions\ApiException;
use Mollie\Api\Exceptions\NetworkRequestException;
use Mollie\Api\Exceptions\RequestException;
use Mollie\Api\MollieApiClient;
use Mollie\Api\Resources\Method;
use Mollie\Api\Resources\Payment;
use Mollie\Api\Resources\Refund;
use Throwable;

/**
 * Official Mollie PHP SDK adapter. SDK types stay inside this class.
 *
 * Core ships the SDK, so this adapter runs on mollie/mollie-api-php 3 (Core 0.0.4 and older)
 * and 4 (later Core). Version 4 returns enums for statuses and types and typed properties that
 * stay uninitialized when a response omits them; every read below goes through scalar() or
 * `??` so both majors give the same arrays.
 */
final class SdkMollieApi implements MollieApi
{
    /**
     * @param  ClientInterface|null  $httpClient  Guzzle client for the SDK; null uses the SDK default.
     *                                            Tests pass one with a mock handler.
     */
    public function __construct(
        private readonly string $apiKey,
        private readonly ?ClientInterface $httpClient = null,
    ) {}

    public function createPayment(array $payload, ?string $idempotencyKey = null): array
    {
        return $this->run(function (MollieApiClient $client) use ($payload, $idempotencyKey): array {
            if (is_string($idempotencyKey) && $idempotencyKey !== '') {
                $client->setIdempotencyKey($idempotencyKey);
            }

            $payment = $client->payments->create($payload);

            return $this->paymentToArray($payment);
        });
    }

    public function getPayment(string $id): array
    {
        return $this->run(function (MollieApiClient $client) use ($id): array {
            return $this->paymentToArray($client->payments->get($id));
        });
    }

    public function cancelPayment(string $id): array
    {
        return $this->run(function (MollieApiClient $client) use ($id): array {
            return $this->paymentToArray($client->payments->cancel($id));
        });
    }

    public function refundPayment(string $paymentId, array $payload, ?string $idempotencyKey = null): array
    {
        return $this->run(function (MollieApiClient $client) use ($paymentId, $payload, $idempotencyKey): array {
            if (is_string($idempotencyKey) && $idempotencyKey !== '') {
                $client->setIdempotencyKey($idempotencyKey);
            }

            /** @var Refund $refund */
            $refund = $client->paymentRefunds->createForId($paymentId, $payload);

            return [
                'id' => (string) $refund->id,
                'status' => $this->scalar($refund->status ?? null),
                'payment_id' => $paymentId,
            ];
        });
    }

    public function listEnabledMethods(): array
    {
        return $this->run(function (MollieApiClient $client): array {
            $methods = [];
            foreach ($client->methods->allEnabled() as $method) {
                if (! $method instanceof Method) {
                    continue;
                }
                $methods[] = [
                    'id' => (string) $method->id,
                    'description' => $this->scalar($method->description ?? null),
                    'icon' => $this->officialMethodIcon($method->image ?? null),
                ];
            }

            return $methods;
        });
    }

    public function createCustomer(array $payload): array
    {
        return $this->run(function (MollieApiClient $client) use ($payload): array {
            $customer = $client->customers->create($payload);

            return [
                'id' => (string) $customer->id,
                'name' => $this->scalar($customer->name ?? null),
                'email' => $this->scalar($customer->email ?? null),
            ];
        });
    }

    private function officialMethodIcon(mixed $image): ?string
    {
        $svg = is_object($image) ? ($image->svg ?? null) : null;
        if (! is_string($svg) || ! filter_var($svg, FILTER_VALIDATE_URL)) {
            return null;
        }

        $parts = parse_url($svg);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        if (($parts['scheme'] ?? null) !== 'https' || ! ($host === 'mollie.com' || str_ends_with($host, '.mollie.com'))) {
            return null;
        }

        return $svg;
    }

    /**
     * @template T
     *
     * @param  callable(MollieApiClient): T  $callback
     * @return T
     */
    private function run(callable $callback): mixed
    {
        try {
            $client = new MollieApiClient($this->httpClient);
            $client->setApiKey($this->apiKey);

            return $callback($client);
        } catch (NetworkRequestException $exception) {
            throw MollieProviderException::unknown('mollie::messages.health.unreachable');
        } catch (ApiException|RequestException $exception) {
            throw MollieProviderException::failed('mollie::messages.errors.create_failed');
        } catch (Throwable $exception) {
            report($exception);
            throw MollieProviderException::unknown('mollie::messages.health.unreachable');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentToArray(Payment $payment): array
    {
        $checkout = null;
        if (isset($payment->_links->checkout->href) && is_string($payment->_links->checkout->href)) {
            $checkout = $payment->_links->checkout->href;
        }

        $amountRefunded = null;
        if (isset($payment->amountRefunded->value, $payment->amountRefunded->currency)) {
            $amountRefunded = [
                'value' => (string) $payment->amountRefunded->value,
                'currency' => (string) $payment->amountRefunded->currency,
            ];
        }

        $amount = [
            'value' => (string) $payment->amount->value,
            'currency' => (string) $payment->amount->currency,
        ];

        $customerId = $payment->customerId ?? null;
        $mandateId = $payment->mandateId ?? null;
        $metadata = $payment->metadata ?? null;

        return [
            'id' => (string) $payment->id,
            'status' => $this->scalar($payment->status ?? null),
            'mode' => $this->scalar($payment->mode ?? null),
            'checkout_url' => $checkout,
            'is_cancelable' => (bool) ($payment->isCancelable ?? false),
            'sequence_type' => $this->scalar($payment->sequenceType ?? null),
            'customer_id' => is_string($customerId) && $customerId !== '' ? $customerId : null,
            'mandate_id' => is_string($mandateId) && $mandateId !== '' ? $mandateId : null,
            'amount' => $amount,
            'amount_refunded' => $amountRefunded,
            'metadata' => is_array($metadata) ? $metadata : (array) ($metadata ?? []),
        ];
    }

    /**
     * A status, mode or type as the API string: SDK 4 returns backed enums (or the raw string for
     * values it does not know yet), SDK 3 returns strings.
     */
    private function scalar(mixed $value): string
    {
        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        return is_scalar($value) ? (string) $value : '';
    }
}
