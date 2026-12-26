<?php

namespace Shetabit\Multipay\Exceptions;

use Shetabit\Multipay\Contracts\UnclearAnswer;

/**
 * The gateway or the network has not decided about the payment yet: verify it again later.
 */
class TimeoutException extends InvalidPaymentException implements UnclearAnswer
{
}
