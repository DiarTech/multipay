<?php

namespace Shetabit\Multipay\Tests\Support;

use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\RedirectionForm;

/**
 * A driver of an application, whose verification is the `verify` closure of its settings. The closure gets the http
 * client of the package.
 */
class ScriptedDriver extends Driver
{
    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object) $settings;
    }

    public function purchase(): string|int|null
    {
        return null;
    }

    public function pay(): RedirectionForm
    {
        return $this->redirectWithForm('');
    }

    public function verify(): ReceiptInterface
    {
        return ($this->settings->verify)($this->newHttpClient());
    }

}
