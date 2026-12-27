<?php

namespace Shetabit\Multipay\Exceptions;

use Exception;
use Shetabit\Multipay\Traits\HasGatewayCode;

class InvalidPaymentException extends Exception
{
    use HasGatewayCode;
}
