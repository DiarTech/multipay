<?php

namespace Shetabit\Multipay\Traits;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;

/**
 * Asks a gateway over its http client.
 *
 * @property Client $client
 */
trait AsksGateway
{
    use SortsAnswers;

    /**
     * Send a request to the gateway, and retrieve its answer whatever its http status is.
     *
     * @param array<string, mixed>                                          $options   the request options of Guzzle
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown without an answer
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    protected function ask(string $method, string $url, array $options, string $exception): ResponseInterface
    {
        try {
            return $this->client->request($method, $url, ['http_errors' => false, ...$options]);
        } catch (GuzzleException $guzzleException) {
            throw new $exception('ارتباط با درگاه پرداخت برقرار نشد.', 0, $guzzleException);
        }
    }

    /**
     * The fields of a JSON answer; an answer that is no object has none.
     *
     * @return array<array-key, mixed>
     */
    protected function fields(ResponseInterface $response): array
    {
        $fields = json_decode((string) $response->getBody(), true);

        return is_array($fields) ? $fields : [];
    }
}
