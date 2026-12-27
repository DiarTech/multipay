<?php
namespace Shetabit\Multipay\Drivers\Jibit;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Psr\SimpleCache\CacheException;
use Psr\SimpleCache\InvalidArgumentException;
use Psr\SimpleCache\CacheInterface;
use chillerlan\SimpleCache\CacheOptions;
use chillerlan\SimpleCache\FileCache;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Http\ClientFactory;

class JibitClient
{
    /**
     * Access token
     */
    public string|null $accessToken = null;

    /**
     * Cache
     */
    private readonly CacheInterface $cache;

    /**
     * HTTP Client.
     */
    private readonly Client $client;

    /**
     * @throws CacheException
     */
    public function __construct(/**
         * API key
         */
        private readonly string $apiKey, /**
         * Secret key
         */
        private readonly string $secretKey, /**
         * Base URL
         */
        public string $baseUrl,
        string $cachePath,
        Client|null $client = null
    ) {
        $this->client = $client ?? ClientFactory::http();

        if (!is_dir($cachePath)) {
            mkdir($cachePath, 0755, true);
        }

        $this->cache = new FileCache(
            new CacheOptions([
                'cacheFilestorage' => $cachePath,
            ])
        );
    }

    /**
     * Request payment
     *
     * @param array<string, mixed> $payload other fields of the purchase; the parameters win, nulls are left out
     * @throws PurchaseFailedException
     */
    public function paymentRequest(
        int|float $amount,
        string|int $referenceNumber,
        string|null $userIdentifier,
        string $callbackUrl,
        string $currency = 'IRR',
        string|null $description = null,
        mixed $additionalData = null,
        array $payload = []
    ) : mixed {
        $this->generateToken();

        $data = [
            'additionalData' => $additionalData,
            'amount' => $amount,
            'callbackUrl' => $callbackUrl,
            'clientReferenceNumber' => (string) $referenceNumber,
            'currency' => $currency,
            'userIdentifier' => $userIdentifier,
            'description' => $description,
        ];

        $data += array_filter($payload, fn (mixed $value) : bool => $value !== null);

        return $this->callApi('/purchases', $data, true);
    }

    /**
     *
     * Get order by ID
     * @param $id
     * @return bool|mixed|string
     * @throws PurchaseFailedException
     */
    public function getOrderById(string $id) : mixed
    {
        $this->generateToken();

        return  $this->callApi('/purchases?purchaseId=' . rawurlencode($id), [], true, 0, 'GET');
    }

    /**
     * Give a purchase or a part of it back
     *
     * @throws PurchaseFailedException
     */
    public function refund(string $purchaseId, int|null $amount = null) : mixed
    {
        $this->generateToken();

        return $this->callApi(
            '/purchases/refund',
            ['purchaseId' => $purchaseId] + ($amount === null ? [] : ['amount' => $amount]),
            true
        );
    }

    /**
     * Get the transfers of all refunds of a purchase
     *
     * @throws PurchaseFailedException
     */
    public function getRefunds(string $purchaseId) : mixed
    {
        $this->generateToken();

        return $this->callApi('/purchases/refunds/' . rawurlencode($purchaseId), [], true, 0, 'GET');
    }

    /**
     * Take a whole purchase back
     *
     * @throws PurchaseFailedException
     */
    public function reverse(string $purchaseId) : mixed
    {
        $this->generateToken();

        return $this->callApi('/purchases/reverse', ['purchaseId' => $purchaseId], true);
    }

    /**
     * Generate token
     *
     * @throws PurchaseFailedException
     * @throws InvalidArgumentException
     */
    private function generateToken(bool $isForce = false) : string
    {
        if ($isForce === false && $this->cache->has($this->cacheKey('accessToken'))) {
            $accessToken = $this->cache->get($this->cacheKey('accessToken'));

            $this->setAccessToken($accessToken);

            return $accessToken;
        }
        if ($this->cache->has($this->cacheKey('refreshToken'))) {
            try {
                return $this->refreshTokens();
            } catch (PurchaseFailedException $exception) {
                // a refused refresh token leaves the api key, but without an answer it would fail as well
                if ($exception->getPrevious() instanceof GuzzleException) {
                    throw $exception;
                }
            }
        }

        return $this->generateNewToken();
    }

    /**
     * The key of a token in the cache, whose folder the terminals of more merchants may share.
     */
    private function cacheKey(string $token): string
    {
        return $token . '-' . hash('xxh128', $this->baseUrl . '|' . $this->apiKey . '|' . $this->secretKey);
    }

    /**
     * Refresh tokens
     * @throws PurchaseFailedException
     * @throws InvalidArgumentException
     */
    private function refreshTokens(): string
    {
        $data = [
            'accessToken' => str_replace('Bearer ', '', (string) $this->cache->get($this->cacheKey('accessToken'))),
            'refreshToken' => $this->cache->get($this->cacheKey('refreshToken')),
        ];

        $result = $this->callApi('/tokens/refresh', $data, false);

        if (empty($result['accessToken']) || empty($result['refreshToken'])) {
            throw new PurchaseFailedException('Refresh token encountered an error.');
        }

        if (!empty($result['accessToken'])) {
            $this->cache->set($this->cacheKey('accessToken'), 'Bearer ' . $result['accessToken'], 24 * 60 * 60 - 60);
            $this->cache->set($this->cacheKey('refreshToken'), $result['refreshToken'], 48 * 60 * 60 - 60);

            $this->setAccessToken('Bearer ' . $result['accessToken']);
            $this->setRefreshToken($result['refreshToken']);

            return 'ok';
        }

        throw new PurchaseFailedException('Refresh token encountered an error.');
    }

    /**
     * Send a request to Jibit
     *
     * @param $url
     * @param $arrayData
     * @return bool|mixed|string
     * @throws PurchaseFailedException
     */
    private function callApi(string $url, array $arrayData, bool $haveAuth = false, int $try = 0, string $method = 'POST') : mixed
    {
        try {
            $response = $this->client->request($method, $this->baseUrl . $url, [
                'headers' => [
                    'User-Agent' => 'Jibit.class Rest Api',
                    'Authorization' => $haveAuth ? (string) $this->getAccessToken() : '',
                ],
                'json' => $arrayData,
                'http_errors' => false,
            ]);
        } catch (GuzzleException $exception) {
            throw new PurchaseFailedException('Jibit could not be reached.', 0, $exception);
        }

        $result = json_decode((string) $response->getBody(), true);

        if (empty($result['errors'])) {
            return $result;
        }

        if ($haveAuth && ($result['errors'][0]['code'] ?? null) === 'security.auth_required') {
            $this->generateToken(true);

            if ($try === 0) {
                return $this->callApi($url, $arrayData, $haveAuth, 1, $method);
            }

            throw new PurchaseFailedException('Authentication encountered an error.');
        }

        return $result;
    }

    /**
     * Get access token
     */
    public function getAccessToken() : string|null
    {
        return $this->accessToken;
    }

    /**
     * Set access token
     */
    public function setAccessToken(string|null $accessToken): void
    {
        $this->accessToken = $accessToken;
    }

    /**
     * Set refresh token
     */
    public function setRefreshToken(mixed $refreshToken) : void
    {
    }

    /**
     * Generate new token
     *
     * @throws PurchaseFailedException
     * @throws InvalidArgumentException
     */
    private function generateNewToken(): string
    {
        $data = [
            'apiKey' => $this->apiKey,
            'secretKey' => $this->secretKey,
        ];

        $result = $this->callApi('/tokens', $data);

        if (empty($result['accessToken']) || empty($result['refreshToken'])) {
            throw new PurchaseFailedException('Token generation encoutered an error.');
        }

        if (! empty($result['accessToken'])) {
            $this->cache->set($this->cacheKey('accessToken'), 'Bearer ' . $result['accessToken'], 24 * 60 * 60 - 60);
            $this->cache->set($this->cacheKey('refreshToken'), $result['refreshToken'], 48 * 60 * 60 - 60);

            $this->setAccessToken('Bearer ' . $result['accessToken']);
            $this->setRefreshToken($result['refreshToken']);

            return 'ok';
        }

        throw new PurchaseFailedException('Token generation encoutered an error.');
    }

    /**
     * Verify payment
     *
     * @return bool|mixed|string
     * @throws PurchaseFailedException
     */
    public function paymentVerify(string $purchaseId) : mixed
    {
        $this->generateToken();
        $data = [];

        return $this->callApi('/purchases/' . rawurlencode($purchaseId) . '/verify', $data, true, 0, 'GET');
    }
}
