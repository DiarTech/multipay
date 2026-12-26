<?php

namespace Shetabit\Multipay\Tests;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Contracts\GatewayRefusal;
use Shetabit\Multipay\Contracts\UnclearAnswer;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Payment;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\Tests\Support\ScriptedDriver;

/**
 * What the payment makes of a step that fails, also in the drivers of an application, which know nothing of it.
 */
class StepTest extends TestCase
{
    private const string DECLINED = '{"error":"card declined"}';

    /**
     * @param Closure(Client): Receipt        $verify  what the driver does
     * @param list<Response|ConnectException> $answers what the client of the package gets
     */
    private function payment(Closure $verify, array $answers = [], array $http = []): Payment
    {
        $config = $this->config();
        $config['map']['scripted'] = ScriptedDriver::class;
        $config['drivers']['scripted'] = ['verify' => $verify];
        $config['http'] = $http + ($answers === [] ? [] : [
            'handler' => HandlerStack::create(new MockHandler($answers)),
        ]);

        return new Payment($config)->via('scripted');
    }

    private function failure(Payment $payment): InvalidPaymentException
    {
        try {
            $payment->verify();
        } catch (InvalidPaymentException $exception) {
            return $exception;
        }

        $this->fail('The step did not fail.');
    }

    private static function lost(): ConnectException
    {
        return new ConnectException('Timed out', new Request('POST', 'https://gateway.test/secret-path'));
    }

    #[DataProvider('statuses')]
    public function testAnHttpStatusTheClientThrowsForIsAFailedStep(int $status, bool $isUnclear): void
    {
        $exception = $this->failure($this->payment(
            static fn (Client $client) => $client->post('https://gateway.test/secret-path'),
            [new Response($status, [], self::DECLINED)]
        ));

        $this->assertSame($isUnclear, $exception instanceof UnclearAnswer);
        $this->assertNotInstanceOf(GatewayRefusal::class, $exception);
        $this->assertSame($isUnclear ? 0 : $status, $exception->getCode());
        $this->assertStringNotContainsString('secret-path', $exception->getMessage());
        $this->assertStringNotContainsString('declined', $exception->getMessage());
        $this->assertInstanceOf(BadResponseException::class, $exception->getPrevious());
    }

    public static function statuses(): array
    {
        return ['a wrong key' => [401, false], 'not found' => [404, false], 'too many' => [429, true], [503, true]];
    }

    #[DataProvider('ownClients')]
    public function testTheAnswerOfAClientOfTheDriverItselfCountsToo(
        Response|ConnectException $answer,
        bool $isUnclear
    ): void {
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([$answer]))]);

        $exception = $this->failure($this->payment(static function () use ($client): never {
            try {
                $client->post('https://gateway.test');
            } catch (GuzzleException $exception) {
                throw new InvalidPaymentException('card declined', 51, $exception);
            }
        }));

        $this->assertSame($isUnclear, $exception instanceof UnclearAnswer);
        $this->assertSame('card declined', $exception->getMessage());
        $this->assertSame(51, $exception->getCode());
    }

    public static function ownClients(): array
    {
        return [
            'a clear refusal' => [new Response(422, [], self::DECLINED), false],
            'an error page' => [new Response(422, [], '<html></html>'), true],
            'an error of the server' => [new Response(500, [], self::DECLINED), true],
            'no answer' => [self::lost(), true],
        ];
    }

    public function testAClearAnswerDoesNotMakeUpForALostOne(): void
    {
        $exception = $this->failure($this->payment(static function (Client $client): never {
            try {
                $client->post('https://gateway.test/verify');
            } catch (GuzzleException) {
                $client->get('https://gateway.test/status');
            }

            throw new InvalidPaymentException('failed');
        }, [self::lost(), new Response(200, [], '{"status":"paid"}')]));

        $this->assertInstanceOf(UnclearAnswer::class, $exception);
    }

    public function testASettingTheClientDoesNotTakeIsNoOutage(): void
    {
        $payment = $this->payment(
            static fn (Client $client) => $client->post('https://127.0.0.1:1'),
            [],
            ['verify' => __DIR__.'/no-such-bundle.pem']
        );

        $this->expectException(InvalidArgumentException::class);

        $payment->verify();
    }

    public function testAMistakeOfTheDriverItselfStaysWhatItIs(): void
    {
        $this->expectException(\LogicException::class);

        $this->payment(static fn (): never => throw new \LogicException('a mistake'))->verify();
    }
}
