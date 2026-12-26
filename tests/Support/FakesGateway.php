<?php

namespace Shetabit\Multipay\Tests\Support;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Shetabit\Multipay\Payment;
use Shetabit\Multipay\Request;

/**
 * Answers the requests of any driver from a queue, the way an application does it: with the `http` setting.
 */
trait FakesGateway
{
    /**
     * The requests the driver has sent.
     *
     * @var array<int, array{request: RequestInterface, response: mixed, options: array<string, mixed>}>
     */
    protected array $sent = [];

    /**
     * A payment with the given driver, whose gateway gives the given answers.
     *
     * @param list<Response|\Throwable|\Closure> $answers a closure makes its answer from the request
     * @param array<string, mixed>      $settings
     * @param array<string, mixed>      $callback the fields the payer comes back with
     */
    protected function paymentWith(
        string $driver,
        array $answers,
        array $settings = [],
        array $callback = []
    ): Payment {
        $this->sent = [];

        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::history($this->sent));

        return (new Payment())
            ->via($driver)
            ->config($settings)
            ->config('http', ['handler' => $stack, 'wsdl' => $settings['http']['wsdl'] ?? []])
            ->request(new Request($callback, $callback));
    }

    /**
     * An answer of the gateway: an array is sent as JSON, a string as it is.
     */
    protected function answer(array|string $body, int $status = 200): Response
    {
        return new Response($status, [], is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : $body);
    }

    /**
     * The JSON the driver sent with the request at the given position.
     */
    protected function sentJson(int $index = 0): array
    {
        return json_decode((string) $this->sent[$index]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The url of the request at the given position.
     */
    protected function sentUrl(int $index = 0): string
    {
        return (string) $this->sent[$index]['request']->getUri();
    }
}
