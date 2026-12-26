<?php

namespace Shetabit\Multipay\Exceptions;

use Shetabit\Multipay\Contracts\GatewayRefusal;

/**
 * The gateway answered that the payment did not succeed.
 */
class PaymentRefusedException extends InvalidPaymentException implements GatewayRefusal
{
    //
}
