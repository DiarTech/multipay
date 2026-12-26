<?php

namespace Shetabit\Multipay\Exceptions;

use Shetabit\Multipay\Contracts\UnclearAnswer;

/**
 * The refund was sent, but the gateway gave no clear answer to it: the money may be on its way back already.
 */
class UnclearRefundException extends InvalidRefundException implements UnclearAnswer
{
    //
}
