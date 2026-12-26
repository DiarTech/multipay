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
 * It only remembers whether a request was sent and the last answer, to tell a refusal from no clear answer.
 */
final class Traffic
{
    private bool $sent = false;

    private ResponseInterface|null $answer = null;

    /**
     * Forget the requests of the step before.
     */
    public function reset(): void
    {
        $this->sent = false;
        $this->answer = null;
    }

    /**
     * The given handler of the http client, or the default one, with its requests watched.
     */
    public function watch(callable|null $handler): Closure
    {
        $handler ??= HandlerStack::create();

        return function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            $this->sent = true;
            $this->answer = null;

            return $handler($request, $options)->then(
                function (ResponseInterface $response): ResponseInterface {
                    return $this->answer = $response;
                },
                function (mixed $reason): PromiseInterface {
                    $this->answer = $reason instanceof BadResponseException ? $reason->getResponse() : null;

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
     * Whether the gateway answered the last request with something that has a meaning, a refusal included.
     *
     * An error of the server, a page for people and an empty or broken body have none.
     */
    public function isAnswered(): bool
    {
        if ($this->answer === null
            || $this->answer->getStatusCode() >= 500
            || in_array($this->answer->getStatusCode(), [408, 429], true)
        ) {
            return false;
        }

        return Answer::hasMeaning((string) $this->answer->getBody());
    }
}
