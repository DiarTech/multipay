<?php

namespace Shetabit\Multipay\Contracts;

use Throwable;

/**
 * The gateway answered, and its answer is a clear no: the money was not taken, or not given back.
 *
 * A driver only reports a refusal for an answer whose meaning the documentation of its gateway tells.
 */
interface GatewayRefusal extends Throwable
{
    //
}
