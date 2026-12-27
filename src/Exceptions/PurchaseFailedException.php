<?php

namespace Shetabit\Multipay\Exceptions;

use Exception;
use Shetabit\Multipay\Traits\HasGatewayCode;

class PurchaseFailedException extends Exception
{
    use HasGatewayCode;
}
