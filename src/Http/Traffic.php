<?php

namespace Shetabit\Multipay\Http;

use Closure;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * What went between a driver and its gateway during one step of a payment.
 *
 * It only remembers whether a request was sent, whether one got no answer, and the last answer, to tell a refusal from
 * no clear answer.
 */
final class Traffic
{
    private bool $sent = false;

    private bool $lost = false;

    private ResponseInterface|null $answer = null;

    /**
     * Forget the requests of the step.
     */
    public function reset(): void
    {
        $this->sent = false;
        $this->lost = false;
        $this->answer = null;
    }

    /**
     * The given handler of the http client, or the default one, with its requests watched.
     */
    public function watch(callable|null $handler): Closure
    {
        $handler ??= HandlerStack::create();

        return function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            // it throws for a setting it does not take, like the path of a certificate bundle, and sends nothing then
            $promise = $handler($request, $options);

            $this->sent = true;
            $this->answer = null;

            return $promise->then(
                function (ResponseInterface $response): ResponseInterface {
                    return $this->answer = $response;
                },
                function (mixed $reason): PromiseInterface {
                    $this->answer = $reason instanceof BadResponseException ? $reason->getResponse() : null;
                    $this->lost = $this->lost || $this->answer === null;

                    return Create::rejectionFor($reason);
                }
            );
        };
    }

    /**
     * Whether the driver sent a request at all.
     */
    public function isSent(): bool
    {
        return $this->sent;
    }

    /**
     * Whether the gateway answered every request of the step, and the last one with something that has a meaning.
     *
     * A request without an answer may have done its work, whatever the gateway answers to the next one.
     */
    public function isAnswered(): bool
    {
        return !$this->lost && $this->answer !== null && Answer::isClear($this->answer);
    }
}
