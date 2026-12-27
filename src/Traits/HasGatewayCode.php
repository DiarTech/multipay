<?php

namespace Shetabit\Multipay\Traits;

/**
 * Keeps the code of the gateway as it came. The code of an exception is a number, and many gateways answer with words.
 */
trait HasGatewayCode
{
    private string|int|null $gatewayCode = null;

    /**
     * Keep the code the gateway answered with.
     */
    public function withGatewayCode(string|int|null $gatewayCode): static
    {
        $this->gatewayCode = $gatewayCode === '' ? null : $gatewayCode;

        return $this;
    }

    /**
     * Retrieve the code the gateway answered with, like `INVALID_AMOUNT` or 51, or null when the driver got none.
     */
    public function getGatewayCode(): string|int|null
    {
        return $this->gatewayCode;
    }
}
