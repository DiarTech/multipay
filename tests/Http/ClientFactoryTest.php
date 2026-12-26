<?php

namespace Shetabit\Multipay\Tests\Http;

use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Shetabit\Multipay\Http\ClientFactory;
use Shetabit\Multipay\Tests\Support\FakesGateway;
use Shetabit\Multipay\Tests\TestCase;

class ClientFactoryTest extends TestCase
{
    use FakesGateway;

    public function testEveryRequestHasTimeLimitsAndACheckedCertificate(): void
    {
        $this->paymentWith('zibal', [$this->answer(['result' => 100, 'status' => 1])])->transactionId(1)->inquiry();

        $this->assertSame(10, $this->sent[0]['options']['connect_timeout']);
        $this->assertSame(30, $this->sent[0]['options']['timeout']);
        $this->assertTrue($this->sent[0]['options']['verify']);
    }

    public function testTheSettingOfADriverWinsOverTheOneOfTheConfig(): void
    {
        $config = $this->config();
        $config['http'] = ['timeout' => 5, 'connect_timeout' => 2];

        $payment = $this->paymentWith('zibal', [$this->answer(['result' => 100, 'status' => 1])]);
        $handler = null;

        (function () use (&$handler): void {
            $handler = $this->settings['http']['handler'];
        })->call($payment);

        new \Shetabit\Multipay\Payment($config)
            ->via('zibal')
            ->config('http', ['timeout' => 7, 'handler' => $handler])
            ->transactionId(1)
            ->inquiry();

        $this->assertSame(7, $this->sent[0]['options']['timeout']);
        $this->assertSame(2, $this->sent[0]['options']['connect_timeout']);
    }

    #[DataProvider('settingsWithoutACheck')]
    public function testNoSettingSwitchesTheCheckOfTheCertificateOff(array $settings): void
    {
        $this->expectException(InvalidArgumentException::class);

        ClientFactory::http([], $settings);
    }

    public static function settingsWithoutACheck(): array
    {
        return [
            'verify is false' => [['verify' => false]],
            'verify is zero' => [['verify' => 0]],
            'verify is empty' => [['verify' => '']],
            'curl without the peer' => [['curl' => [CURLOPT_SSL_VERIFYPEER => false]]],
            'curl without the host' => [['curl' => [CURLOPT_SSL_VERIFYHOST => 0]]],
            'curl without the peer of a proxy' => [['curl' => [CURLOPT_PROXY_SSL_VERIFYPEER => false]]],
            'curl without the host of a proxy' => [['curl' => [CURLOPT_PROXY_SSL_VERIFYHOST => 0]]],
            'a stream without the peer' => [['stream_context' => ['ssl' => ['verify_peer' => false]]]],
        ];
    }

    public function testNoDriverSwitchesTheCheckOfTheCertificateOff(): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(__DIR__.'/../../src', FilesystemIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            $code = (string) file_get_contents($file->getPathname());

            $this->assertDoesNotMatchRegularExpression(
                '/[\'"]verify(_peer|_peer_name)?[\'"]\s*=>\s*(false|0)|SSL_VERIFY\w+\s*(,|=>)\s*(false|0)/i',
                $code,
                $file->getPathname()
            );

            // a client of its own would not take the settings of the application; the functions of Atipay have one for
            // whoever calls them without the driver
            if (!in_array($file->getFilename(), ['ClientFactory.php', 'fn.atipay.php'], true)) {
                $this->assertDoesNotMatchRegularExpression(
                    '/new \\\\?(GuzzleHttp\\\\)?(Soap)?Client\(|curl_init\(/',
                    $code,
                    $file->getPathname()
                );
            }
        }
    }
}
