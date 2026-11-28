<?php

namespace App\Domain\DlnaServer;

/** The small part of SOAP a UPnP control point needs: read an action and its arguments, answer or fault. */
final class Soap
{
    private const ENVELOPE = '<?xml version="1.0" encoding="utf-8"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" s:encodingStyle="http://schemas.xmlsoap.org/soap/encoding/"><s:Body>%s</s:Body></s:Envelope>';

    /** @return array{action: string, service: string, args: array<string, string>}|null null for a body that is not a SOAP action */
    public static function parse(string $body): ?array
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument;
        $loaded = $dom->loadXML($body, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded) {
            return null;
        }

        $soapBody = $dom->getElementsByTagNameNS('http://schemas.xmlsoap.org/soap/envelope/', 'Body')->item(0);
        foreach ($soapBody?->childNodes ?? [] as $node) {
            if (!$node instanceof \DOMElement) {
                continue;
            }

            $args = [];
            foreach ($node->childNodes as $arg) {
                if ($arg instanceof \DOMElement) {
                    $args[$arg->localName] = $arg->textContent;
                }
            }

            return ['action' => $node->localName, 'service' => (string) $node->namespaceURI, 'args' => $args];
        }

        return null;
    }

    /** @param  array<string, scalar>  $values  out arguments, already XML-safe where they hold markup (use `DidlWriter::e`) */
    public static function response(string $action, string $service, array $values): string
    {
        $out = '';
        foreach ($values as $name => $value) {
            $out .= "<{$name}>".DidlWriter::e((string) $value)."</{$name}>";
        }

        return sprintf(self::ENVELOPE, "<u:{$action}Response xmlns:u=\"{$service}\">{$out}</u:{$action}Response>");
    }

    public static function fault(int $code, string $description): string
    {
        return sprintf(self::ENVELOPE, '<s:Fault><faultcode>s:Client</faultcode><faultstring>UPnPError</faultstring><detail>'
            .'<UPnPError xmlns="urn:schemas-upnp-org:control-1-0"><errorCode>'.$code.'</errorCode><errorDescription>'.DidlWriter::e($description).'</errorDescription></UPnPError>'
            .'</detail></s:Fault>');
    }
}
