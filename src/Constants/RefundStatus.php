<?php

namespace Shetabit\Multipay\Constants;

/**
 * How far a refund is that its gateway accepted, the same for every driver.
 */
enum RefundStatus: string
{
    /**
     * The gateway took the refund, and has not told that it is finished: it can still fail.
     */
    case PENDING = 'pending';

    /**
     * The gateway told that the refund is finished.
     */
    case DONE = 'done';
}
