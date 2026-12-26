<?php

namespace Shetabit\Multipay\Tests\Support;

/**
 * Descriptions of SOAP services for the tests, which SoapClient reads from a file instead of the gateway.
 */
final class Wsdl
{
    /**
     * A service whose methods take one object and answer with one, like the ones of Mellat, Parsian and Sizpay.
     *
     * @param array<string, array{list<string>, list<string>}> $operations the fields of the request and of the answer
     *                                                                     of every method, by its name
     */
    public static function wrapped(string $location, array $operations): string
    {
        $types = $messages = $ports = $bindings = '';
        $fields = static fn (array $names): string => implode('', array_map(
            static fn (string $name): string => '<x:element name="'.$name.'" type="x:anyType" minOccurs="0"/>',
            $names
        ));

        foreach ($operations as $name => [$request, $answer]) {
            $types .= '<x:element name="'.$name.'"><x:complexType><x:sequence>'.$fields($request)
                .'</x:sequence></x:complexType></x:element><x:element name="'.$name.'Response"><x:complexType>'
                .'<x:sequence>'.$fields($answer).'</x:sequence></x:complexType></x:element>';
            $messages .= '<message name="'.$name.'In"><part name="parameters" element="t:'.$name.'"/></message>'
                .'<message name="'.$name.'Out"><part name="parameters" element="t:'.$name.'Response"/></message>';
            $ports .= self::port($name);
            $bindings .= '<operation name="'.$name.'"><s:operation soapAction="'.$name.'"/><input><s:body '
                .'use="literal"/></input><output><s:body use="literal"/></output></operation>';
        }

        return self::file($location, 'document', $types, $messages, $ports, $bindings);
    }

    /**
     * A service whose methods take a list of values and answer with one, like the ones of Saman and Yekpay.
     *
     * @param array<string, list<string>> $operations the parameters of every method, by its name
     */
    public static function rpc(string $location, array $operations): string
    {
        $messages = $ports = $bindings = '';

        foreach ($operations as $name => $parameters) {
            $messages .= '<message name="'.$name.'In">'.implode('', array_map(
                static fn (string $parameter): string => '<part name="'.$parameter.'" type="x:anyType"/>',
                $parameters
            )).'</message><message name="'.$name.'Out"><part name="result" type="x:string"/></message>';
            $ports .= self::port($name);
            $body = '<s:body use="encoded" namespace="urn:gateway" '
                .'encodingStyle="http://schemas.xmlsoap.org/soap/encoding/"/>';
            $bindings .= '<operation name="'.$name.'"><s:operation soapAction="'.$name.'"/><input>'.$body
                .'</input><output>'.$body.'</output></operation>';
        }

        return self::file($location, 'rpc', '', $messages, $ports, $bindings);
    }

    /**
     * The answer of a service to the given method.
     *
     * @param array<string, mixed> $fields
     */
    public static function answer(string $operation, array $fields): string
    {
        $xml = static function (array $fields) use (&$xml): string {
            $elements = '';

            foreach ($fields as $name => $value) {
                $elements .= '<'.$name.'>'
                    .(is_array($value) ? $xml($value) : htmlspecialchars((string) $value, ENT_XML1))
                    .'</'.$name.'>';
            }

            return $elements;
        };

        return '<?xml version="1.0" encoding="utf-8"?><e:Envelope xmlns:e="http://schemas.xmlsoap.org/soap/envelope/">'
            .'<e:Body><'.$operation.'Response xmlns="urn:gateway">'.$xml($fields).'</'.$operation.'Response>'
            .'</e:Body></e:Envelope>';
    }

    private static function port(string $name): string
    {
        return '<operation name="'.$name.'"><input message="t:'.$name.'In"/><output message="t:'.$name
            .'Out"/></operation>';
    }

    private static function file(
        string $location,
        string $style,
        string $types,
        string $messages,
        string $ports,
        string $bindings
    ): string {
        $xml = '<?xml version="1.0" encoding="utf-8"?><definitions name="Gateway" targetNamespace="urn:gateway" '
            .'xmlns="http://schemas.xmlsoap.org/wsdl/" xmlns:t="urn:gateway" '
            .'xmlns:x="http://www.w3.org/2001/XMLSchema" xmlns:s="http://schemas.xmlsoap.org/wsdl/soap/">'
            .'<types><x:schema targetNamespace="urn:gateway" elementFormDefault="qualified">'.$types
            .'</x:schema></types>'.$messages.'<portType name="GatewayPort">'.$ports.'</portType>'
            .'<binding name="GatewayBinding" type="t:GatewayPort"><s:binding style="'.$style.'" '
            .'transport="http://schemas.xmlsoap.org/soap/http"/>'.$bindings.'</binding><service name="GatewayService">'
            .'<port name="GatewayPort" binding="t:GatewayBinding"><s:address location="'.$location.'"/></port>'
            .'</service></definitions>';

        $path = sys_get_temp_dir().'/multipay-'.hash('sha256', $xml).'.wsdl';

        if (!is_file($path)) {
            file_put_contents($path, $xml);
        }

        return $path;
    }
}
