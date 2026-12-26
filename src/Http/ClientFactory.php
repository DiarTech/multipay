<?php

namespace Shetabit\Multipay\Http;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\BadResponseException;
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
     * @param array<string, mixed> $settings the `http` setting of the application, which wins; a driver may still give
     *                                       a single request the time limit its gateway asks for
     */
    public static function http(array $options = [], array $settings = []): Client
    {
        unset($settings['wsdl']);

        return new Client(self::options($options, $settings));
    }

    /**
     * The soap client of a driver, which sends its calls with the http client of the driver.
     *
     * The description of the service (WSDL) is read with that client too, unless PHP has it in its cache. The `wsdl` key
     * of the `http` setting names a local copy to read instead, by the url it replaces.
     *
     * Some gateways describe their service at an https url, but give its address as an http one: the calls go to the
     * https address then, so that nobody between the server and the gateway can answer them.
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

        // an anonymous class, so that the package loads without ext-soap
        return new class ($wsdl, $settings['wsdl'][$wsdl] ?? $wsdl, $options, $http) extends SoapClient {
            private CookieJar|null $cookies = null;

            public function __construct(
                private readonly string $url,
                string $wsdl,
                array $options,
                private readonly Client $http
            ) {
                $loader = libxml_get_external_entity_loader();
                $failure = null;

                // PHP asks it for the description, and for the files the description refers to
                libxml_set_external_entity_loader(
                    function (string|null $public, string|null $file) use (&$failure): mixed {
                        try {
                            return $this->open((string) $file);
                        } catch (GuzzleException $exception) {
                            $failure = $exception;

                            return null;
                        }
                    }
                );

                try {
                    // PHP warns about what the fault tells, which an application may turn into another exception
                    @parent::__construct($wsdl, $options);
                } catch (SoapFault $fault) {
                    throw $failure === null ? $fault : new SoapFault(
                        'WSDL',
                        'Could not read the description of the service'.self::reason($failure).'.'
                    );
                } finally {
                    libxml_set_external_entity_loader($loader);
                }
            }

            /**
             * Read a file of the description with the http client; a local one is left to PHP.
             *
             * @return resource|string
             */
            private function open(string $file): mixed
            {
                if (preg_match('#^https?://#i', $file) !== 1) {
                    return $file;
                }

                $body = $this->http->request('GET', $this->secure($file), [
                    'headers' => ['User-Agent' => 'PHP-SOAP/'.PHP_VERSION],
                    'http_errors' => true,
                ])->getBody();
                $stream = fopen('php://temp', 'r+');
                fwrite($stream, (string) $body);
                rewind($stream);

                return $stream;
            }

            /**
             * The https url of an http one at the host whose description was read over https.
             */
            private function secure(string $url): string
            {
                $host = parse_url($url, PHP_URL_HOST);
                $isSecured = parse_url($this->url, PHP_URL_SCHEME) === 'https'
                    && is_string($host)
                    && strcasecmp($host, (string) parse_url($this->url, PHP_URL_HOST)) === 0
                    && in_array(parse_url($url, PHP_URL_PORT), [null, 80], true);

                return $isSecured
                    ? (string) preg_replace('#^http://([^/:]+)(:80)?(?=/|$)#i', 'https://$1', $url)
                    : $url;
            }

            /**
             * Why there is no answer, without the url and the answer the message of the client holds.
             */
            private static function reason(GuzzleException $exception): string
            {
                $response = $exception instanceof BadResponseException ? $exception->getResponse() : null;

                if ($response !== null) {
                    return ' (http status '.$response->getStatusCode().')';
                }

                // the number is only in the message, in every version of the client
                return preg_match('/^cURL error \d+/', $exception->getMessage(), $error) === 1 ? " ($error[0])" : '';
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
                    $response = $this->http->request('POST', $this->secure($location), [
                        'headers' => ['User-Agent' => 'PHP-SOAP/'.PHP_VERSION] + $headers,
                        'body' => $request,
                        'cookies' => $this->cookies ??= new CookieJar(),
                        'allow_redirects' => ['strict' => true],
                        'http_errors' => false,
                    ]);
                } catch (GuzzleException $exception) {
                    // what SoapClient itself throws when it can not reach the service
                    throw new SoapFault('HTTP', 'Could not get an answer of the service'.self::reason($exception).'.');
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
            CURLOPT_PROXY_SSL_VERIFYPEER,
            CURLOPT_PROXY_SSL_VERIFYHOST,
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
}
