<?php

namespace Shetabit\Multipay\Contracts;

use Throwable;

/**
 * Nobody knows yet what became of the request: it timed out, or its answer was an error page, empty or broken.
 *
 * The gateway may have done what it was asked, so neither treat it as a refusal nor simply repeat it: ask the
 * gateway for the state of the payment first.
 */
interface UnclearAnswer extends Throwable
{
    //
}
