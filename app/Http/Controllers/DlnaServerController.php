<?php

namespace App\Http\Controllers;

use App\Domain\DlnaServer\ContentTree;
use App\Domain\DlnaServer\Descriptions;
use App\Domain\DlnaServer\DidlWriter;
use App\Domain\DlnaServer\DlnaServerSettings;
use App\Domain\DlnaServer\SearchSyntax;
use App\Domain\DlnaServer\Soap;
use App\Domain\DlnaServer\SortCriteria;
use App\Models\File;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * ReMoment as a DLNA MediaServer (docs/architecture/import-and-dlna-server.md, part C): the device description, the two
 * service descriptions and the SOAP control points of ContentDirectory (Browse) and ConnectionManager.
 *
 * Unauthenticated like `/stream` and the REST API, but only for the private network: a request from a public address is
 * refused, UPnP over the internet has no use and is a risk. Nothing answers until the owner switches it on.
 */
class DlnaServerController extends Controller
{
    public function __construct(private ContentTree $tree) {}

    public function description(Request $request): Response
    {
        return $this->xml($request, Descriptions::device(), 'text/xml');
    }

    public function contentDirectoryDescription(Request $request): Response
    {
        return $this->xml($request, Descriptions::contentDirectory(), 'text/xml');
    }

    public function connectionManagerDescription(Request $request): Response
    {
        return $this->xml($request, Descriptions::connectionManager(), 'text/xml');
    }

    public function contentDirectory(Request $request): Response
    {
        if ($refused = $this->refuse($request)) {
            return $refused;
        }

        $call = Soap::parse($request->getContent());
        if ($call === null) {
            return $this->soap(Soap::fault(401, 'Invalid Action'), 500);
        }

        $service = Descriptions::CONTENT_DIRECTORY;
        $args = $call['args'];

        $response = match ($call['action']) {
            'Browse' => $this->browse($args, $service, $this->lacksFlac($request)),
            'Search' => $this->search($args, $service, $this->lacksFlac($request)),
            'GetSearchCapabilities' => $this->soap(Soap::response('GetSearchCapabilities', $service, ['SearchCaps' => 'dc:title,dc:creator,upnp:artist,upnp:album,upnp:genre,upnp:class'])),
            'GetSortCapabilities' => $this->soap(Soap::response('GetSortCapabilities', $service, ['SortCaps' => implode(',', SortCriteria::PROPERTIES)])),
            'GetSystemUpdateID' => $this->soap(Soap::response('GetSystemUpdateID', $service, ['Id' => DlnaServerSettings::updateId()])),
            default => $this->soap(Soap::fault(401, 'Invalid Action'), 500),
        };
        $this->logCall($request, $call['action'], $args, $response);

        return $response;
    }

    /** One line per call in storage/logs/dlna-*.log: who asked what, and how much came back. */
    private function logCall(Request $request, string $action, array $args, Response $response): void
    {
        $body = (string) $response->getContent();
        $count = fn (string $tag) => preg_match('/<'.$tag.'>(\d+)</', $body, $m) ? (int) $m[1] : null;
        Log::channel('dlna')->info($action, [
            'client' => $request->ip(),
            'agent' => $request->userAgent(),
            'args' => $args,
            'status' => $response->getStatusCode(),
            'returned' => $count('NumberReturned'),
            'total' => $count('TotalMatches'),
            'ms' => defined('LARAVEL_START') ? (int) round((microtime(true) - LARAVEL_START) * 1000) : null,
        ]);
    }

    public function connectionManager(Request $request): Response
    {
        if ($refused = $this->refuse($request)) {
            return $refused;
        }

        $call = Soap::parse($request->getContent());
        $service = Descriptions::CONNECTION_MANAGER;

        return match ($call['action'] ?? null) {
            'GetProtocolInfo' => $this->soap(Soap::response('GetProtocolInfo', $service, ['Source' => $this->protocolInfo(), 'Sink' => ''])),
            'GetCurrentConnectionIDs' => $this->soap(Soap::response('GetCurrentConnectionIDs', $service, ['ConnectionIDs' => '0'])),
            'GetCurrentConnectionInfo' => $this->soap(Soap::response('GetCurrentConnectionInfo', $service, [
                'RcsID' => -1, 'AVTransportID' => -1, 'ProtocolInfo' => '', 'PeerConnectionManager' => '', 'PeerConnectionID' => -1, 'Direction' => 'Output', 'Status' => 'OK',
            ])),
            default => $this->soap(Soap::fault(401, 'Invalid Action'), 500),
        };
    }

    /** @param  array<string, string>  $args */
    private function browse(array $args, string $service, bool $lossy = false): Response
    {
        $id = (string) ($args['ObjectID'] ?? '0');
        $flag = (string) ($args['BrowseFlag'] ?? '');
        $start = (int) ($args['StartingIndex'] ?? 0);
        $count = (int) ($args['RequestedCount'] ?? 0);

        if (!in_array($flag, ['BrowseMetadata', 'BrowseDirectChildren'], true) || $start < 0 || $count < 0) {
            return $this->soap(Soap::fault(402, 'Invalid Args'), 500);
        }

        if ($flag === 'BrowseMetadata') {
            $object = $this->tree->metadata($id);
            if ($object === null) {
                return $this->soap(Soap::fault(701, 'No such object'), 500);
            }
            $objects = [$object];
            $total = 1;
        } else {
            try {
                $page = $this->tree->children($id, $start, $count, (string) ($args['SortCriteria'] ?? ''));
            } catch (SearchSyntax $e) {
                return $this->soap(Soap::fault(709, $e->getMessage()), 500);
            }
            if ($page === null) {
                return $this->soap(Soap::fault($this->tree->metadata($id) === null ? 701 : 710, $this->tree->metadata($id) === null ? 'No such object' : 'No such container'), 500);
            }
            ['objects' => $objects, 'total' => $total] = $page;
        }

        return $this->soap(Soap::response('Browse', $service, [
            'Result' => DidlWriter::write($objects, $lossy), 'NumberReturned' => count($objects), 'TotalMatches' => $total, 'UpdateID' => DlnaServerSettings::updateId(),
        ]));
    }

    /** @param  array<string, string>  $args */
    private function search(array $args, string $service, bool $lossy = false): Response
    {
        $start = (int) ($args['StartingIndex'] ?? 0);
        $count = (int) ($args['RequestedCount'] ?? 0);
        if ($start < 0 || $count < 0) {
            return $this->soap(Soap::fault(402, 'Invalid Args'), 500);
        }

        try {
            $page = $this->tree->search((string) ($args['ContainerID'] ?? '0'), (string) ($args['SearchCriteria'] ?? ''), (string) ($args['SortCriteria'] ?? ''), $start, $count);
        } catch (SearchSyntax $e) {
            // 709 is the sort error, 708 the search one; the message of a sort failure starts with "Cannot sort".
            return $this->soap(Soap::fault(str_starts_with($e->getMessage(), 'Cannot sort') ? 709 : 708, $e->getMessage()), 500);
        }

        if ($page === null) {
            return $this->soap(Soap::fault(710, 'No such container'), 500);
        }

        return $this->soap(Soap::response('Search', $service, [
            'Result' => DidlWriter::write($page['objects'], $lossy), 'NumberReturned' => count($page['objects']), 'TotalMatches' => $page['total'], 'UpdateID' => DlnaServerSettings::updateId(),
        ]));
    }

    /** The MIME types of the files we serve, as the source protocols of ConnectionManager. */
    /** Whether the client is known (config/dlna_server.php, by User-Agent or X-AV-Client-Info) not to play FLAC. */
    private function lacksFlac(Request $request): bool
    {
        $agent = strtolower($request->userAgent().' '.$request->header('X-AV-Client-Info', ''));
        foreach ((array) config('dlna_server.no_flac_clients', []) as $needle) {
            if ($needle !== '' && str_contains($agent, strtolower($needle))) {
                return true;
            }
        }

        return false;
    }

    private function protocolInfo(): string
    {
        $mimes = File::where('status', File::PRESENT)->whereNotNull('mime_type')->distinct()->pluck('mime_type')->all() ?: ['audio/mpeg', 'audio/flac'];

        return implode(',', array_map(fn ($m) => 'http-get:*:'.$m.':*', $mimes));
    }

    private function xml(Request $request, string $body, string $type): Response
    {
        return $this->refuse($request) ?? response($body, 200, ['Content-Type' => $type.'; charset="utf-8"']);
    }

    private function soap(string $body, int $status = 200): Response
    {
        return response($body, $status, ['Content-Type' => 'text/xml; charset="utf-8"', 'EXT' => '', 'Server' => 'ReMoment UPnP/1.0']);
    }

    /** 404 while switched off, 403 for a public address. */
    private function refuse(Request $request): ?Response
    {
        if (!DlnaServerSettings::enabled()) {
            return response('', 404);
        }

        $ip = (string) $request->ip();
        // Private, loopback and link-local addresses pass; a public one does not.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
            return response('The DLNA server answers on the private network only.', 403);
        }

        return null;
    }
}
