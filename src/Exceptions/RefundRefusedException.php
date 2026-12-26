<?php

namespace Shetabit\Multipay\Exceptions;

use Shetabit\Multipay\Contracts\GatewayRefusal;

/**
 * The gateway answered that it does not give the money back.
 */
class RefundRefusedException extends InvalidRefundException implements GatewayRefusal
{
    //
}
