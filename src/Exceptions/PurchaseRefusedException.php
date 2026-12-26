<?php

namespace Shetabit\Multipay\Exceptions;

use Shetabit\Multipay\Contracts\GatewayRefusal;

/**
 * The gateway answered that it does not accept the purchase.
 */
class PurchaseRefusedException extends PurchaseFailedException implements GatewayRefusal
{
    //
}
