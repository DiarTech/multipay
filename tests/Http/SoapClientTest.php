<?php

namespace Shetabit\Multipay\Tests\Http;

use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Shetabit\Multipay\Http\ClientFactory;
use Shetabit\Multipay\Tests\Support\Wsdl;
use Shetabit\Multipay\Tests\TestCase;
use SoapFault;

/**
 * The soap client reads the description of a service and calls the service with the http client of the application.
 */
#[RequiresPhpExtension('soap')]
class SoapClientTest extends TestCase
{
    private array $sent = [];

    private function client(string $wsdl, array $answers, array $settings = []): \SoapClient
    {
        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::history($this->sent));

        return ClientFactory::soap($wsdl, ['cache_wsdl' => WSDL_CACHE_NONE], ['handler' => $stack] + $settings);
    }

    private function urls(): array
    {
        return array_map(static fn (array $sent): string => (string) $sent['request']->getUri(), $this->sent);
    }

    private static function description(string $location): string
    {
        return (string) file_get_contents(Wsdl::wrapped($location, ['pay' => [['amount'], ['return']]]));
    }

    private static function answer(): Response
    {
        return new Response(200, [], Wsdl::answer('pay', ['return' => '0']));
    }

    public function testItReadsTheDescriptionAndCallsTheService(): void
    {
        $client = $this->client('https://gateway.test/pay?wsdl', [
            new Response(200, [], self::description('https://gateway.test/pay')),
            self::answer(),
        ], ['timeout' => 3, 'proxy' => 'http://proxy.test:8080']);

        $this->assertSame('0', $client->pay(['amount' => 1])->return);
        $this->assertSame(['https://gateway.test/pay?wsdl', 'https://gateway.test/pay'], $this->urls());

        foreach ($this->sent as $sent) {
            $this->assertSame(3, $sent['options']['timeout']);
            $this->assertSame('http://proxy.test:8080', $sent['options']['proxy']);
            $this->assertTrue($sent['options']['verify']);
        }
    }

    public function testItReadsTheFilesTheDescriptionRefersTo(): void
    {
        $service = str_replace(
            '<types>',
            '<import namespace="urn:part" location="http://gateway.test/pay?wsdl=part"/><types>',
            self::description('https://gateway.test/pay')
        );

        $client = $this->client('https://gateway.test/pay?wsdl', [
            new Response(200, [], $service),
            new Response(200, [], '<?xml version="1.0"?><definitions targetNamespace="urn:part" '
                .'xmlns="http://schemas.xmlsoap.org/wsdl/"/>'),
            self::answer(),
        ]);

        $this->assertSame('0', $client->pay(['amount' => 1])->return);
        $this->assertSame('https://gateway.test/pay?wsdl=part', $this->urls()[1]);
    }

    #[DataProvider('addresses')]
    public function testItDoesNotLeaveHttps(string $wsdl, string $address, string $called): void
    {
        $this->client($wsdl, [new Response(200, [], self::description($address)), self::answer()])
            ->pay(['amount' => 1]);

        $this->assertSame($called, $this->urls()[1]);
    }

    public static function addresses(): array
    {
        $wsdl = 'https://gateway.test/pay?wsdl';

        return [
            'an http address' => [$wsdl, 'http://gateway.test/pay', 'https://gateway.test/pay'],
            'an http address with its port' => [$wsdl, 'http://Gateway.test:80/pay', 'https://gateway.test/pay'],
            'an address of another port' => [$wsdl, 'http://gateway.test:8080/pay', 'http://gateway.test:8080/pay'],
            'an address of another host' => [$wsdl, 'http://other.test/pay', 'http://other.test/pay'],
            'a service without https' => [
                'http://gateway.test/a?wsdl', 'http://gateway.test/a', 'http://gateway.test/a',
            ],
        ];
    }

    #[DataProvider('failures')]
    public function testItTellsWhyThereIsNoAnswer(Closure $step, string $code, string $message): void
    {
        $loader = libxml_get_external_entity_loader();

        try {
            $step(fn (array $answers): \SoapClient => $this->client('https://gateway.test/secret?wsdl', $answers));
            $this->fail('The service answered.');
        } catch (SoapFault $fault) {
            $this->assertSame($code, $fault->faultcode);
            $this->assertSame($message, $fault->getMessage());
        }

        $this->assertSame($loader, libxml_get_external_entity_loader());
    }

    public static function failures(): array
    {
        $lost = static fn (int $error): ConnectException => new ConnectException(
            "cURL error $error: failed for https://gateway.test/secret",
            new Request('POST', 'https://gateway.test/secret')
        );
        $description = new Response(200, [], self::description('https://gateway.test/secret'));

        return [
            'no description' => [
                static fn (Closure $client) => $client([$lost(60)]),
                'WSDL',
                'Could not read the description of the service (cURL error 60).',
            ],
            'an error instead of a description' => [
                static fn (Closure $client) => $client([new Response(502, [], 'secret')]),
                'WSDL',
                'Could not read the description of the service (http status 502).',
            ],
            'no answer' => [
                static fn (Closure $client) => $client([$description, $lost(28)])->pay(['amount' => 1]),
                'HTTP',
                'Could not get an answer of the service (cURL error 28).',
            ],
        ];
    }
}
