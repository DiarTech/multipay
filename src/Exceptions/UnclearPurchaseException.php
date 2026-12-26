<?php

namespace Shetabit\Multipay\Exceptions;

use Shetabit\Multipay\Contracts\UnclearAnswer;

/**
 * The purchase was sent, but the gateway gave no clear answer to it.
 */
class UnclearPurchaseException extends PurchaseFailedException implements UnclearAnswer
{
    //
}
