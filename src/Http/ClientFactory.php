<?php

namespace Shetabit\Multipay\Http;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use SoapClient;
use SoapFault;

/**
 * Creates the clients the drivers talk to their gateways with.
 *
 * The application changes them with the `http` setting, which takes the request options of Guzzle: the time limits,
 * a proxy, a certificate bundle, or a handler that answers, logs or masks the requests. It can not switch the check
 * of the certificates off.
 */
final class ClientFactory
{
    /**
     * The time limits in seconds of a request, unless the application or the driver sets others.
     */
    public const array DEFAULTS = [
        'connect_timeout' => 10,
        'timeout' => 30,
    ];

    /**
     * The http client of a driver.
     *
     * @param array<string, mixed> $options  what the gateway needs, set by its driver
     * @param array<string, mixed> $settings the `http` setting of the application, which wins
     */
    public static function http(array $options = [], array $settings = []): Client
    {
        unset($settings['wsdl']);

        return new Client(self::options($options, $settings));
    }

    /**
     * The soap client of a driver, which sends its calls with the http client of the driver.
     *
     * The description of the service (WSDL) is read by PHP itself, with the same time limit and the same check of the
     * certificate. The `wsdl` key of the `http` setting names a local copy to read instead, by the url it replaces.
     *
     * @param array<string, mixed> $options  the options of SoapClient
     * @param array<string, mixed> $settings the `http` setting of the application
     * @param string|null          $ciphers  the TLS ciphers the gateway needs, when the default ones do not fit
     *
     * @throws SoapFault
     */
    public static function soap(
        string $wsdl,
        array $options = [],
        array $settings = [],
        string|null $ciphers = null
    ): SoapClient {
        $http = self::http($ciphers === null ? [] : ['curl' => [CURLOPT_SSL_CIPHER_LIST => $ciphers]], $settings);

        $options['stream_context'] = self::streamContext(self::options([], $settings), $ciphers);

        // an anonymous class, so that the package loads without ext-soap
        return new class ($settings['wsdl'][$wsdl] ?? $wsdl, $options, $http) extends SoapClient {
            private CookieJar|null $cookies = null;

            public function __construct(string $wsdl, array $options, private readonly Client $http)
            {
                parent::__construct($wsdl, $options);
            }

            public function __doRequest(
                string $request,
                string $location,
                string $action,
                int $version,
                bool $oneWay = false,
                string|null $uriParserClass = null
            ): string|null {
                $headers = $version === SOAP_1_2
                    ? ['Content-Type' => 'application/soap+xml; charset=utf-8; action="'.$action.'"']
                    : ['Content-Type' => 'text/xml; charset=utf-8', 'SOAPAction' => '"'.$action.'"'];

                try {
                    $response = $this->http->request('POST', $location, [
                        'headers' => ['User-Agent' => 'PHP-SOAP/'.PHP_VERSION] + $headers,
                        'body' => $request,
                        'cookies' => $this->cookies ??= new CookieJar(),
                        'allow_redirects' => ['strict' => true],
                        'http_errors' => false,
                    ]);
                } catch (GuzzleException) {
                    // what SoapClient itself throws when it can not reach the service
                    throw new SoapFault('HTTP', 'Could not get an answer of the service.');
                }

                if ($oneWay) {
                    return null;
                }

                $answer = (string) $response->getBody();

                // SoapClient would take it for an answer without a value
                if (trim($answer) === '') {
                    throw new SoapFault('HTTP', 'The service gave an empty answer.');
                }

                return $answer;
            }
        };
    }

    /**
     * The options of the client: the ones of the application win over the ones of the driver.
     */
    private static function options(array $options, array $settings): array
    {
        self::requireCertificates($settings);

        foreach (['headers', 'curl'] as $group) {
            if (is_array($options[$group] ?? null) && is_array($settings[$group] ?? null)) {
                $settings[$group] = array_replace($options[$group], $settings[$group]);
            }
        }

        // a setting without a value leaves the one of the package alone
        $settings = array_filter($settings, static fn (mixed $value): bool => $value !== null);

        return array_replace(self::DEFAULTS, ['verify' => true], $options, $settings);
    }

    /**
     * Refuse the settings that switch the check of the certificate of the gateway off.
     *
     * Without the check, anybody between the server and the gateway can answer that an unpaid order is paid. A gateway
     * whose certificate PHP does not know needs the path of a certificate bundle in `verify` instead.
     *
     * @throws InvalidArgumentException
     */
    private static function requireCertificates(array $settings): void
    {
        $verify = $settings['verify'] ?? true;
        $curl = array_intersect_key((array) ($settings['curl'] ?? []), array_flip([
            CURLOPT_SSL_VERIFYPEER,
            CURLOPT_SSL_VERIFYHOST,
        ]));
        $ssl = array_intersect_key((array) ($settings['stream_context']['ssl'] ?? []), array_flip([
            'verify_peer',
            'verify_peer_name',
            'allow_self_signed',
        ]));

        if (($verify !== true && (!is_string($verify) || $verify === '')) || $curl !== [] || $ssl !== []) {
            throw new InvalidArgumentException(
                'The certificate of a gateway is always checked. Set the "verify" option of the "http" setting to the '
                .'path of a certificate bundle if PHP does not know the certificate.'
            );
        }
    }

    /**
     * The stream context SoapClient reads the description of the service with.
     *
     * @return resource
     */
    private static function streamContext(array $options, string|null $ciphers): mixed
    {
        $ssl = ['verify_peer' => true, 'verify_peer_name' => true];

        if (is_string($options['verify'])) {
            $ssl[is_dir($options['verify']) ? 'capath' : 'cafile'] = $options['verify'];
        }

        if ($ciphers !== null) {
            $ssl['ciphers'] = $ciphers;
        }

        // zero means no limit to Guzzle; the `default_socket_timeout` of PHP counts here then
        $http = (float) $options['timeout'] > 0 ? ['timeout' => (float) $options['timeout']] : [];

        return stream_context_create(['ssl' => $ssl, 'http' => $http]);
    }
}
