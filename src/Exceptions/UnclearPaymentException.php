<?php

namespace Shetabit\Multipay\Exceptions;

use Shetabit\Multipay\Contracts\UnclearAnswer;

/**
 * The gateway gave no clear answer about the payment, which may have succeeded.
 */
class UnclearPaymentException extends InvalidPaymentException implements UnclearAnswer
{
    //
}
