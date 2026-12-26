<?php

namespace Shetabit\Multipay\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Http\Answer;
use Shetabit\Multipay\Tests\TestCase;

class AnswerTest extends TestCase
{
    #[DataProvider('bodies')]
    public function testItTellsABodyWithAMeaning(string $body, bool $expected): void
    {
        $this->assertSame($expected, Answer::hasMeaning($body));
    }

    public static function bodies(): array
    {
        return [
            'an object' => ['{"result":202}', true],
            'a number' => ['-1', true],
            'zero' => ['0', true],
            'a text of json' => ['"token"', true],
            'xml' => ['<?xml version="1.0"?><a><b>1</b></a>', true],
            'soap' => ['<soap:Envelope xmlns:soap="x"><soap:Body/></soap:Envelope>', true],
            'an empty body' => ['', false],
            'spaces' => ["  \n", false],
            'an empty object' => ['{}', false],
            'an empty list' => ['[]', false],
            'null' => ['null', false],
            'a broken object' => ['{"result":2', false],
            'a page' => ['<!DOCTYPE html><html></html>', false],
            'a page without a type' => ['<html lang="fa"></html>', false],
            'plain text' => ['Bad gateway', false],
            'a declared page' => ['<?xml version="1.0"?><html></html>', false],
            'a heading' => ['<h1>502 Bad Gateway</h1>', false],
            'an error of PHP' => ["<br />\n<b>Fatal error</b>: Uncaught Error", false],
            'the body of a page' => ['<body>down</body>', false],
        ];
    }

    #[DataProvider('tokens')]
    public function testItTellsABareToken(string $body, bool $expected): void
    {
        $this->assertSame($expected, Answer::isToken($body));
    }

    public static function tokens(): array
    {
        return [
            'a token' => ['eyJhb.GciOi-J_9', true],
            'a quoted token' => ['"abc123"', true],
            'an empty body' => ['', false],
            'null' => ['null', false],
            'a sentence' => ['Service unavailable', false],
            'an object' => ['{"a":1}', false],
        ];
    }
}
