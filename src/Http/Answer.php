<?php

namespace Shetabit\Multipay\Http;

/**
 * Tells the body of an answer that has a meaning from an error page, an empty body and a broken one.
 */
final class Answer
{
    /**
     * Whether the body is a JSON or XML document that says something, a refusal included.
     *
     * Plain text does not count: it may as well be the message of a proxy.
     */
    public static function hasMeaning(string $body): bool
    {
        $body = trim($body);

        if (str_starts_with($body, '<')) {
            return preg_match('/^(<\?xml[^>]*>\s*)?<([\w.-]+:)?(?!html\b|!doctype\b)[\w.-]+[\s>\/]/i', $body) === 1;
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
