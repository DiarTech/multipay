<?php

namespace Shetabit\Multipay;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Exception;

/**
 * What a gateway told about a payment, by the same names for every driver.
 *
 * A fact the gateway did not tell is null. The details of the receipt and of the inquiry still hold the answer of the
 * gateway by its own names.
 */
final readonly class PaymentFacts
{
    /**
     * PaymentFacts constructor.
     *
     * @param int|null             $amount           the amount of the payment in rials
     * @param string|null          $referenceNumber  the number of the payment in the banking network (RRN)
     * @param string|null          $cardNumber       the masked number of the card of the payer
     * @param string|null          $cardHash         the hash the gateway gives for the card, to recognize it again
     * @param int|null             $fee              what the gateway charges for the payment, in rials
     * @param CarbonImmutable|null $paidAt           when the payer paid
     * @param bool                 $cardFromCallback whether the card came with the browser of the payer, who can change
     *                                               it: show it, but do not recognize a card by it
     */
    public function __construct(
        public int|null $amount = null,
        public string|null $referenceNumber = null,
        public string|null $cardNumber = null,
        public string|null $cardHash = null,
        public int|null $fee = null,
        public CarbonImmutable|null $paidAt = null,
        public bool $cardFromCallback = false,
    ) {
    }

    /**
     * Read the facts from the fields of an answer, whatever their type: what is missing or malformed is no fact.
     *
     * The time is a date, a unix timestamp in seconds, or a Gregorian text like `2026-12-26 18:30:00`, which is Tehran
     * time unless it tells its own zone.
     */
    public static function read(
        mixed $amount = null,
        mixed $referenceNumber = null,
        mixed $cardNumber = null,
        mixed $cardHash = null,
        mixed $fee = null,
        mixed $paidAt = null,
        bool $cardFromCallback = false,
    ): self {
        return new self(
            self::rials($amount),
            self::text($referenceNumber),
            self::text($cardNumber),
            self::text($cardHash),
            self::rials($fee),
            self::time($paidAt),
            $cardFromCallback,
        );
    }

    private static function rials(mixed $value): int|null
    {
        // some gateways group the digits, like 1,000,000
        if (is_string($value) && preg_match('/^\d{1,3}(,\d{3})+$/', trim($value)) === 1) {
            $value = str_replace(',', '', $value);
        }

        return is_numeric($value) && (float) $value >= 0 ? (int) round((float) $value) : null;
    }

    private static function time(mixed $value): CarbonImmutable|null
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value);
        }

        if (is_int($value) && $value > 0) {
            return CarbonImmutable::createFromTimestamp($value, 'Asia/Tehran');
        }

        // a year of the Persian calendar looks the same, but is no time of this one
        if (!is_string($value) || preg_match('/^2\d{3}[-\/]\d{2}[-\/]\d{2}/', $value) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, 'Asia/Tehran');
        } catch (Exception) {
            return null;
        }
    }

    private static function text(mixed $value): string|null
    {
        $text = is_string($value) || is_int($value) ? trim((string) $value) : '';

        return $text === '' ? null : $text;
    }
}
