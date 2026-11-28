<?php

namespace App\Domain\DlnaServer;

use App\Domain\Storage\StreamUrl;

/** The XML documents a UPnP control point fetches: the device description and the two service descriptions (SCPD). */
final class Descriptions
{
    public const CONTENT_DIRECTORY = 'urn:schemas-upnp-org:service:ContentDirectory:1';

    public const CONNECTION_MANAGER = 'urn:schemas-upnp-org:service:ConnectionManager:1';

    private const XML = '<?xml version="1.0" encoding="utf-8"?>';

    public static function device(): string
    {
        $e = DidlWriter::e(...);
        $base = StreamUrl::base();
        $service = fn (string $type, string $id, string $path) => '<service><serviceType>'.$type.'</serviceType><serviceId>urn:upnp-org:serviceId:'.$id.'</serviceId>'
            .'<SCPDURL>/upnp/'.$path.'.xml</SCPDURL><controlURL>/upnp/'.$path.'/control</controlURL><eventSubURL>/upnp/'.$path.'/event</eventSubURL></service>';

        return self::XML.'<root xmlns="urn:schemas-upnp-org:device-1-0" xmlns:dlna="urn:schemas-dlna-org:device-1-0"><specVersion><major>1</major><minor>0</minor></specVersion>'
            .'<device><deviceType>urn:schemas-upnp-org:device:MediaServer:1</deviceType>'
            .'<friendlyName>'.$e(DlnaServerSettings::friendlyName()).'</friendlyName>'
            .'<manufacturer>ReMoment</manufacturer>'
            .'<modelDescription>ReMoment music library</modelDescription><modelName>ReMoment Server</modelName><modelNumber>1</modelNumber>'
            .'<UDN>'.$e(DlnaServerSettings::udn()).'</UDN>'
            .'<dlna:X_DLNADOC>DMS-1.50</dlna:X_DLNADOC>'
            .'<presentationURL>'.$e($base.'/').'</presentationURL>'
            .'<serviceList>'.$service(self::CONTENT_DIRECTORY, 'ContentDirectory', 'ContentDirectory').$service(self::CONNECTION_MANAGER, 'ConnectionManager', 'ConnectionManager').'</serviceList>'
            .'</device></root>';
    }

    public static function contentDirectory(): string
    {
        return self::scpd([
            'GetSearchCapabilities' => [['SearchCaps', 'out', 'SearchCapabilities']],
            'GetSortCapabilities' => [['SortCaps', 'out', 'SortCapabilities']],
            'GetSystemUpdateID' => [['Id', 'out', 'SystemUpdateID']],
            'Search' => [
                ['ContainerID', 'in', 'A_ARG_TYPE_ObjectID'], ['SearchCriteria', 'in', 'A_ARG_TYPE_SearchCriteria'], ['Filter', 'in', 'A_ARG_TYPE_Filter'],
                ['StartingIndex', 'in', 'A_ARG_TYPE_Index'], ['RequestedCount', 'in', 'A_ARG_TYPE_Count'], ['SortCriteria', 'in', 'A_ARG_TYPE_SortCriteria'],
                ['Result', 'out', 'A_ARG_TYPE_Result'], ['NumberReturned', 'out', 'A_ARG_TYPE_Count'], ['TotalMatches', 'out', 'A_ARG_TYPE_Count'], ['UpdateID', 'out', 'A_ARG_TYPE_UpdateID'],
            ],
            'Browse' => [
                ['ObjectID', 'in', 'A_ARG_TYPE_ObjectID'], ['BrowseFlag', 'in', 'A_ARG_TYPE_BrowseFlag'], ['Filter', 'in', 'A_ARG_TYPE_Filter'],
                ['StartingIndex', 'in', 'A_ARG_TYPE_Index'], ['RequestedCount', 'in', 'A_ARG_TYPE_Count'], ['SortCriteria', 'in', 'A_ARG_TYPE_SortCriteria'],
                ['Result', 'out', 'A_ARG_TYPE_Result'], ['NumberReturned', 'out', 'A_ARG_TYPE_Count'], ['TotalMatches', 'out', 'A_ARG_TYPE_Count'], ['UpdateID', 'out', 'A_ARG_TYPE_UpdateID'],
            ],
        ], [
            'A_ARG_TYPE_ObjectID' => ['string'], 'A_ARG_TYPE_Result' => ['string'], 'A_ARG_TYPE_SearchCriteria' => ['string'], 'A_ARG_TYPE_Filter' => ['string'], 'A_ARG_TYPE_SortCriteria' => ['string'],
            'A_ARG_TYPE_BrowseFlag' => ['string', ['BrowseMetadata', 'BrowseDirectChildren']], 'A_ARG_TYPE_Index' => ['ui4'], 'A_ARG_TYPE_Count' => ['ui4'], 'A_ARG_TYPE_UpdateID' => ['ui4'],
            'SearchCapabilities' => ['string'], 'SortCapabilities' => ['string'], 'SystemUpdateID' => ['ui4', null, true],
        ]);
    }

    public static function connectionManager(): string
    {
        return self::scpd([
            'GetProtocolInfo' => [['Source', 'out', 'SourceProtocolInfo'], ['Sink', 'out', 'SinkProtocolInfo']],
            'GetCurrentConnectionIDs' => [['ConnectionIDs', 'out', 'CurrentConnectionIDs']],
            'GetCurrentConnectionInfo' => [
                ['ConnectionID', 'in', 'A_ARG_TYPE_ConnectionID'], ['RcsID', 'out', 'A_ARG_TYPE_RcsID'], ['AVTransportID', 'out', 'A_ARG_TYPE_AVTransportID'],
                ['ProtocolInfo', 'out', 'A_ARG_TYPE_ProtocolInfo'], ['PeerConnectionManager', 'out', 'A_ARG_TYPE_ConnectionManager'],
                ['PeerConnectionID', 'out', 'A_ARG_TYPE_ConnectionID'], ['Direction', 'out', 'A_ARG_TYPE_Direction'], ['Status', 'out', 'A_ARG_TYPE_ConnectionStatus'],
            ],
        ], [
            'SourceProtocolInfo' => ['string', null, true], 'SinkProtocolInfo' => ['string', null, true], 'CurrentConnectionIDs' => ['string', null, true],
            'A_ARG_TYPE_ConnectionStatus' => ['string', ['OK', 'ContentFormatMismatch', 'InsufficientBandwidth', 'UnreliableChannel', 'Unknown']],
            'A_ARG_TYPE_ConnectionManager' => ['string'], 'A_ARG_TYPE_Direction' => ['string', ['Input', 'Output']], 'A_ARG_TYPE_ProtocolInfo' => ['string'],
            'A_ARG_TYPE_ConnectionID' => ['i4'], 'A_ARG_TYPE_AVTransportID' => ['i4'], 'A_ARG_TYPE_RcsID' => ['i4'],
        ]);
    }

    /**
     * @param  array<string, list<array{0: string, 1: string, 2: string}>>  $actions  name => [argument, direction, related variable]
     * @param  array<string, array{0: string, 1?: list<string>|null, 2?: bool}>  $variables  name => [type, allowed values, sends events]
     */
    private static function scpd(array $actions, array $variables): string
    {
        $xml = self::XML.'<scpd xmlns="urn:schemas-upnp-org:service-1-0"><specVersion><major>1</major><minor>0</minor></specVersion><actionList>';
        foreach ($actions as $name => $arguments) {
            $xml .= '<action><name>'.$name.'</name><argumentList>';
            foreach ($arguments as [$argument, $direction, $variable]) {
                $xml .= '<argument><name>'.$argument.'</name><direction>'.$direction.'</direction><relatedStateVariable>'.$variable.'</relatedStateVariable></argument>';
            }
            $xml .= '</argumentList></action>';
        }
        $xml .= '</actionList><serviceStateTable>';
        foreach ($variables as $name => $definition) {
            $xml .= '<stateVariable sendEvents="'.(($definition[2] ?? false) ? 'yes' : 'no').'"><name>'.$name.'</name><dataType>'.$definition[0].'</dataType>';
            if (!empty($definition[1])) {
                $xml .= '<allowedValueList>'.implode('', array_map(fn ($v) => '<allowedValue>'.$v.'</allowedValue>', $definition[1])).'</allowedValueList>';
            }
            $xml .= '</stateVariable>';
        }

        return $xml.'</serviceStateTable></scpd>';
    }
}
