<?php

namespace Shetabit\Multipay\Tests\Drivers;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\Feature;
use Shetabit\Multipay\Payment;
use Shetabit\Multipay\Tests\TestCase;

/**
 * An application can only switch to another driver when the drivers share
 * their methods, so a driver offers what the gateway can do beyond purchase,
 * pay and verify through the feature contracts, not through methods of its own.
 */
class DriverFeaturesTest extends TestCase
{
    #[DataProvider('drivers')]
    public function testADriverHasNoPublicMethodsBesideItsContracts(string $driver): void
    {
        $allowed = $this->publicMethodsOf(Driver::class);

        foreach (Feature::cases() as $feature) {
            if ($feature->isSupportedBy($driver)) {
                $allowed = [...$allowed, ...$this->publicMethodsOf($feature->contract())];
            }
        }

        $this->assertSame(
            [],
            array_values(array_diff($this->publicMethodsOf($driver), $allowed)),
            "Make these methods of $driver protected, or offer them through a feature contract."
        );
    }

    /**
     * The driver classes in the src/Drivers directory, the strategies of the drivers included.
     */
    public static function drivers(): array
    {
        $root = dirname(__DIR__, 2).'/src/';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $root.'Drivers',
            FilesystemIterator::SKIP_DOTS
        ));
        $drivers = [];

        foreach ($files as $file) {
            if (!preg_match('/^[A-Z]\w*\.php$/', $file->getFilename())) {
                continue;
            }

            $class = 'Shetabit\\Multipay\\'.str_replace('/', '\\', substr($file->getPathname(), strlen($root), -4));

            if (is_subclass_of($class, Driver::class) && !new ReflectionClass($class)->isAbstract()) {
                $drivers[$class] = [$class];
            }
        }

        ksort($drivers);

        return $drivers;
    }

    /**
     * The features of a driver are known from its class, without creating it.
     */
    #[DataProvider('featuresOfTheDrivers')]
    public function testThePaymentKnowsTheFeaturesOfADriver(string $driver, array $features): void
    {
        $this->assertSame($features, new Payment($this->config())->via($driver)->features());
    }

    public static function featuresOfTheDrivers(): array
    {
        return [
            'asanpardakht' => ['asanpardakht', [
                Feature::INQUIRY,
                Feature::SETTLE,
                Feature::CANCEL,
                Feature::REFUND,
                Feature::REVERSE,
            ]],
            'bajet' => ['bajet', [Feature::INQUIRY]],
            'behpardakht' => ['behpardakht', [Feature::INQUIRY, Feature::SETTLE, Feature::REFUND, Feature::REVERSE]],
            'digipay' => ['digipay', [Feature::SETTLE, Feature::REFUND, Feature::INQUIRE_REFUND]],
            'irankish' => ['irankish', [Feature::INQUIRY, Feature::REVERSE]],
            'snapppay' => ['snapppay', [
                Feature::INQUIRY,
                Feature::CHECK_ELIGIBILITY,
                Feature::SETTLE,
                Feature::CANCEL,
                Feature::REFUND,
                Feature::UPDATE,
            ]],
            'sepordeh' => ['sepordeh', [Feature::INQUIRY]],
            'irandargahv2' => ['irandargahv2', [Feature::INQUIRY, Feature::REFUND]],
            'stripe' => ['stripe', [Feature::INQUIRY, Feature::REFUND]],
            'paypal' => ['paypal', [Feature::INQUIRY, Feature::REFUND]],
            'skrill' => ['skrill', [Feature::INQUIRY, Feature::REFUND]],
            'cryptomus' => ['cryptomus', [Feature::INQUIRY, Feature::REFUND]],
            'shepa' => ['shepa', [Feature::REFUND]],
            'toman' => ['toman', [Feature::INQUIRY, Feature::CANCEL]],
            'torobpay' => ['torobpay', [
                Feature::INQUIRY,
                Feature::CHECK_ELIGIBILITY,
                Feature::SETTLE,
                Feature::CANCEL,
                Feature::REFUND,
                Feature::UPDATE,
            ]],
            'fanavacard' => ['fanavacard', [Feature::INQUIRY, Feature::REVERSE]],
            'jibit' => ['jibit', [
                Feature::INQUIRY,
                Feature::REFUND,
                Feature::REVERSE,
                Feature::INQUIRE_REFUND,
            ]],
            'nextpay' => ['nextpay', [Feature::REVERSE]],
            'pasargad' => ['pasargad', [Feature::INQUIRY, Feature::SETTLE, Feature::REVERSE]],
            'payping' => ['payping', [Feature::INQUIRY, Feature::REVERSE]],
            'paystar' => ['paystar', [Feature::INQUIRY]],
            'pna' => ['pna', [Feature::INQUIRY, Feature::REVERSE]],
            'saman' => ['saman', [Feature::REVERSE]],
            'sep' => ['sep', [Feature::REVERSE]],
            'sepehr' => ['sepehr', [Feature::REVERSE]],
            'vandar' => ['vandar', [Feature::INQUIRY, Feature::REFUND]],
            'xendit' => ['xendit', [Feature::INQUIRY, Feature::REFUND]],
            'zarinpal' => ['zarinpal', [Feature::INQUIRY, Feature::REFUND, Feature::REVERSE]],
            'zibal' => ['zibal', [Feature::INQUIRY, Feature::REFUND]],
            'local' => ['local', []],
        ];
    }

    #[DataProvider('partialRefundsOfTheDrivers')]
    public function testThePaymentKnowsWhetherADriverRefundsAPartOfAPayment(string $driver, bool $supported): void
    {
        $this->assertSame($supported, new Payment($this->config())->via($driver)->supportsPartialRefunds());
    }

    public static function partialRefundsOfTheDrivers(): array
    {
        return [
            'asanpardakht' => ['asanpardakht', false],
            'behpardakht' => ['behpardakht', true],
            'digipay' => ['digipay', true],
            'shepa' => ['shepa', false],
            'cryptomus' => ['cryptomus', false],
            'snapppay' => ['snapppay', false],
            'torobpay' => ['torobpay', false],
            'jibit' => ['jibit', true],
            'vandar' => ['vandar', true],
            'zarinpal' => ['zarinpal', false],
            'zibal' => ['zibal', true],
            'a driver without refunds' => ['bajet', false],
        ];
    }

    /**
     * @return list<string>
     */
    private function publicMethodsOf(string $class): array
    {
        return array_map(
            fn (ReflectionMethod $method) => $method->getName(),
            new ReflectionClass($class)->getMethods(ReflectionMethod::IS_PUBLIC)
        );
    }
}
