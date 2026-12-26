<?php

namespace Shetabit\Multipay\Http;

use Psr\Http\Message\ResponseInterface;

/**
 * Tells the body of an answer that has a meaning from an error page, an empty body and a broken one.
 */
final class Answer
{
    /**
     * Whether the gateway answered with something that has a meaning, a refusal included.
     *
     * An error of the server, a page for people and an empty or broken body have none.
     */
    public static function isClear(ResponseInterface $response): bool
    {
        return $response->getStatusCode() < 500
            && !in_array($response->getStatusCode(), [408, 429], true)
            && self::hasMeaning((string) $response->getBody());
    }

    /**
     * Whether the body is a JSON or XML document that says something, a refusal included.
     *
     * Plain text does not count: it may as well be the message of a proxy. Neither do bare tags, like the errors PHP
     * prints with a successful http status: XML has to begin with its declaration, or be a SOAP envelope.
     */
    public static function hasMeaning(string $body): bool
    {
        $body = trim($body);

        if (str_starts_with($body, '<')) {
            return preg_match('/^(<\?xml[^>]*>\s*<(?!html\b|!doctype\b)|<([\w.-]+:)?Envelope\b)/i', $body) === 1;
        }

        return !in_array(json_decode($body, true), [null, [], ''], true);
    }

    /**
     * Whether the body is a bare token, for the gateways that answer with nothing else.
     */
    public static function isToken(string $body): bool
    {
        $body = trim($body, " \n\r\t\"");

        return preg_match('/^[\w.+\/=:~-]+$/', $body) === 1
            && !in_array(strtolower($body), ['null', 'true', 'false'], true);
    }
}
