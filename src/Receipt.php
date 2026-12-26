<?php

namespace Shetabit\Multipay;

use Shetabit\Multipay\Abstracts\Receipt as ReceiptAbstract;
use Shetabit\Multipay\Traits\HasDetail;
use Shetabit\Multipay\Traits\HasPaymentFacts;

class Receipt extends ReceiptAbstract
{
    use HasDetail;
    use HasPaymentFacts;

    /**
     * Add given value into details
     */
    public function __set(string $name, mixed $value) : void
    {
        $this->detail($name, $value);
    }

    /**
     * Retrieve given value from details
     */
    public function __get(string $name) : mixed
    {
        return $this->getDetail($name);
    }
}
