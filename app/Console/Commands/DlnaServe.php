<?php

namespace App\Console\Commands;

use App\Domain\DlnaServer\DlnaServerSettings;
use App\Domain\Profile\Profile;
use App\Domain\Storage\StreamUrl;
use App\Integrations\Upnp\Server\SsdpPackets;
use Illuminate\Console\Command;

/**
 * The SSDP announcer of ReMoment as a DLNA MediaServer (docs/architecture/import-and-dlna-server.md, C2): joins the
 * multicast group, answers M-SEARCH and announces alive / byebye, so DLNA clients find the server without typing its
 * address. The HTTP side (description, Browse) is the web app's `/upnp/*`.
 *
 * Needs the host network (multicast does not cross a Docker bridge), like the device listeners. Idles while the setting
 * is off and picks it up when it is switched on, so it can always run under supervisor.
 */
class DlnaServe extends Command
{
    protected $signature = 'dlna:serve {--once : Announce once and exit (a check that the sockets work)}';

    protected $description = 'Announce ReMoment as a DLNA media server over SSDP (needs host networking)';

    private bool $stop = false;

    /** @var resource|\Socket|null */
    private $socket = null;

    private bool $announced = false;

    public function handle(): int
    {
        if (!Profile::allows('library')) {
            $this->error('The DLNA server needs the library, which this profile does not run.');

            return self::FAILURE;
        }
        if (!function_exists('socket_create')) {
            $this->error('The PHP sockets extension is missing.');

            return self::FAILURE;
        }

        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->stop = true);
            pcntl_signal(SIGINT, fn () => $this->stop = true);
        }

        $nextAlive = 0.0;
        /** @var list<array{at: float, to: string, port: int, packet: string}> $pending */
        $pending = [];

        while (!$this->stop) {
            if (!DlnaServerSettings::enabled()) {
                $this->leave();
                if ($this->option('once')) {
                    $this->warn('The DLNA server is switched off (Settings > DLNA).');

                    return self::SUCCESS;
                }
                sleep(10);

                continue;
            }

            if ($this->socket === null && !$this->open()) {
                sleep(10);

                continue;
            }

            $now = microtime(true);
            if ($now >= $nextAlive) {
                $this->announce(true);
                $nextAlive = $now + SsdpPackets::MAX_AGE / 2;
                if ($this->option('once')) {
                    $this->leave();

                    return self::SUCCESS;
                }
            }

            $read = [$this->socket];
            $write = $except = [];
            if (@socket_select($read, $write, $except, 0, 500_000) > 0) {
                $buffer = '';
                $from = '';
                $port = 0;
                if (@socket_recvfrom($this->socket, $buffer, 2048, 0, $from, $port) !== false) {
                    foreach ($this->replies($buffer, $from, $port) as $reply) {
                        $pending[] = $reply;
                    }
                }
            }

            // Replies are spread over the MX window, so a hundred clients do not get a burst at once.
            foreach ($pending as $i => $reply) {
                if (microtime(true) >= $reply['at']) {
                    @socket_sendto($this->socket, $reply['packet'], strlen($reply['packet']), 0, $reply['to'], $reply['port']);
                    unset($pending[$i]);
                }
            }
            $pending = array_values($pending);
        }

        $this->leave();

        return self::SUCCESS;
    }

    /** @return list<array{at: float, to: string, port: int, packet: string}> */
    private function replies(string $datagram, string $from, int $port): array
    {
        $search = SsdpPackets::parseSearch($datagram);
        if ($search === null) {
            return [];
        }

        $location = $this->location($from);
        $replies = [];
        foreach (SsdpPackets::matching(DlnaServerSettings::udn(), $search['st']) as [$st, $usn]) {
            $replies[] = [
                'at' => microtime(true) + mt_rand(0, $search['mx'] * 800) / 1000,
                'to' => $from, 'port' => $port,
                'packet' => SsdpPackets::searchResponse($st, $usn, $location),
            ];
        }

        return $replies;
    }

    private function announce(bool $alive): void
    {
        if ($this->socket === null) {
            return;
        }

        foreach (SsdpPackets::targets(DlnaServerSettings::udn()) as [$nt, $usn]) {
            $packet = SsdpPackets::notify($nt, $usn, $this->location(null), $alive);
            @socket_sendto($this->socket, $packet, strlen($packet), 0, SsdpPackets::ADDRESS, SsdpPackets::PORT);
        }
        $this->announced = $alive;
    }

    /** Says goodbye when it had announced itself, and closes the socket. */
    private function leave(): void
    {
        if ($this->announced) {
            $this->announce(false);
        }
        if ($this->socket !== null) {
            @socket_close($this->socket);
            $this->socket = null;
        }
    }

    private function open(): bool
    {
        $socket = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        if ($socket === false) {
            $this->warn('Could not create a UDP socket.');

            return false;
        }

        @socket_set_option($socket, SOL_SOCKET, SO_REUSEADDR, 1);
        if (defined('SO_REUSEPORT')) {
            @socket_set_option($socket, SOL_SOCKET, SO_REUSEPORT, 1);
        }

        if (!@socket_bind($socket, '0.0.0.0', SsdpPackets::PORT)) {
            $this->warn('Could not bind UDP port 1900: '.socket_strerror(socket_last_error($socket)));
            socket_close($socket);

            return false;
        }

        @socket_set_option($socket, IPPROTO_IP, MCAST_JOIN_GROUP, ['group' => SsdpPackets::ADDRESS, 'interface' => 0]);
        @socket_set_option($socket, IPPROTO_IP, IP_MULTICAST_TTL, 4);

        $this->socket = $socket;
        $this->info('Announcing "'.DlnaServerSettings::friendlyName().'" ('.DlnaServerSettings::udn().')');

        return true;
    }

    /**
     * The description URL as the asking client reaches us: our address on the interface that talks to it (a client on
     * another network gets another address). For the multicast announcement the default route's address is used.
     */
    private function location(?string $peer): string
    {
        $base = parse_url(StreamUrl::base());
        $port = $base['port'] ?? (($base['scheme'] ?? 'http') === 'https' ? 443 : 80);
        $host = (!empty(config('app.stream_url')) ? ($base['host'] ?? null) : null) ?? $this->localAddress($peer ?? '239.255.255.250') ?? ($base['host'] ?? '127.0.0.1');

        return ($base['scheme'] ?? 'http').'://'.$host.':'.$port.'/upnp/description.xml';
    }

    private function localAddress(string $peer): ?string
    {
        $probe = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        if ($probe === false) {
            return null;
        }

        $address = null;
        $port = 0;
        if (@socket_connect($probe, $peer, SsdpPackets::PORT)) {
            @socket_getsockname($probe, $address, $port);
        }
        socket_close($probe);

        return $address && $address !== '0.0.0.0' ? $address : null;
    }
}
