<?php

namespace Shetabit\Multipay\Tests\Services;

use Shetabit\Multipay\Contracts\GatewayRefusal;
use Shetabit\Multipay\Contracts\UnclearAnswer;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Payment;
use Shetabit\Multipay\Tests\Support\FakesGateway;
use Shetabit\Multipay\Tests\TestCase;

/**
 * The services of a gateway as an application uses them, with answers written after the document of the gateway.
 */
abstract class ServiceTestCase extends TestCase
{
    use FakesGateway;

    protected const string REFUSED = 'refused';

    protected const string UNCLEAR = 'unclear';

    protected const string PLAIN = 'plain';

    /**
     * Purchase the invoice, and retrieve the transaction id the gateway gave it.
     */
    protected function purchasedId(Payment $payment): string|int|null
    {
        $purchased = null;

        $payment->purchase(null, static function (mixed $driver, string|int|null $id) use (&$purchased): void {
            $purchased = $id;
        });

        return $purchased;
    }

    /**
     * Assert that the step fails as a refusal, without a clear answer, or without telling which one.
     */
    protected function assertFails(string $kind, callable $step): PurchaseFailedException|InvalidPaymentException
    {
        try {
            $step();
        } catch (PurchaseFailedException|InvalidPaymentException $exception) {
            $this->assertSame($kind, match (true) {
                $exception instanceof GatewayRefusal => self::REFUSED,
                $exception instanceof UnclearAnswer => self::UNCLEAR,
                default => self::PLAIN,
            }, $exception::class.': '.$exception->getMessage());

            return $exception;
        }

        $this->fail('The step did not fail.');
    }
}
