<?php

namespace App\Domain\Players;

use App\Domain\Device\DeviceCache;
use App\Domain\Device\State;
use App\Integrations\ReMoment\PlayerCommands;
use App\Integrations\ReMoment\PlayerDevice;
use App\Models\Client;
use App\Models\Device;
use App\Models\DeviceMeta;
use Illuminate\Http\Request;

/**
 * Clients that have the `player` role (docs/architecture/unified-client-model.md, step 2): the role makes a
 * ReMoment Player device and links it to the client, and the client's `api_token` works on the player routes.
 * The hashed `player_token` of the older players is untouched.
 */
class PlayerClients
{
    /** Device meta that links a player device to its client (the client's id). */
    public const LINK = 'player_client_id';

    public static function isPlayer(Client $client): bool
    {
        return $client->status === 'approved' && in_array('player', $client->activeRoles(), true);
    }

    public static function deviceFor(Client $client): ?Device
    {
        return DeviceMeta::where('key', self::LINK)->where('value', (string) $client->id)->first()?->device;
    }

    /** The client a player device belongs to (the device page's node panel), or null for a player that registered on its own. */
    public static function clientFor(Device $device): ?Client
    {
        $id = DeviceMeta::where('device_id', $device->id)->where('key', self::LINK)->value('value');

        return $id === null ? null : Client::find((int) $id);
    }

    /** The device behind the `api_token` of an approved client with the player role, else null. */
    public static function deviceForApiToken(string $token): ?Device
    {
        if ($token === '') {
            return null;
        }

        $client = Client::where('api_token', $token)->first();

        return $client && self::isPlayer($client) ? self::deviceFor($client) : null;
    }

    /**
     * Makes (or refreshes) the player device of a client whose `player` role is active. Idempotent: a second call
     * only updates the name, the label and what the player can do from the client's latest registration.
     */
    public static function provision(Client $client): ?Device
    {
        if (!self::isPlayer($client)) {
            return null;
        }

        $device = self::deviceFor($client);
        $name = $client->name ?: ($client->label ?: 'Player');

        if ($device === null) {
            $device = PlayerDevice::create($name);
            PlayerDevice::setMeta($device, self::LINK, (string) $client->id);
        } elseif ($device->device_name !== $name) {
            $device->update(['device_name' => $name]);
        }

        $player = (array) ($client->capabilities['player'] ?? []);
        PlayerDevice::configure(
            $device,
            $client->label ?: 'web',
            isset($player['controls']) ? array_values(array_filter((array) $player['controls'], 'is_string')) : null,
            isset($player['formats']) ? array_values(array_filter((array) $player['formats'], 'is_string')) : null,
            is_string($player['profile'] ?? null) ? $player['profile'] : null,
            is_array($player['limits'] ?? null) ? (array) $player['limits'] : null,
        );

        return $device;
    }

    /** The client is going away: the link ends, the device stays (the housekeeping hides it when it is silent). */
    public static function unlink(Client $client): void
    {
        DeviceMeta::where('key', self::LINK)->where('value', (string) $client->id)->delete();
    }

    /** What a player needs to connect: its device, command topic and the broker, as `POST /api/players/register` answers. */
    public static function connection(Device $device, Request $request): array
    {
        return [
            'device_id' => $device->id,
            'command_topic' => PlayerCommands::topic($device->id),
            'last_command_id' => PlayerCommands::lastId($device->id),
            'mqtt' => [
                'host' => config('mqtt.public_host') ?? $request->getHost(),
                'port' => (int) config('mqtt.public_port'),
                'ws_port' => (int) config('mqtt.public_ws_port'),
            ],
        ];
    }

    /** A player that registers or comes back is online until it misses its heartbeats. */
    public static function announce(Device $device): void
    {
        PlayerHousekeeping::touch($device);
        DeviceCache::markListenerAlive($device->id);
        DeviceCache::updateState($device->id, DeviceCache::getState($device->id) ?? State::Standby);
    }

    /**
     * The extra keys of the register and status answers for an approved client with the player role:
     * its `api_token` (the player token too) and the connection. Empty for any other client.
     *
     * @return array<string, mixed>
     */
    public static function answer(Client $client, Request $request): array
    {
        if (!self::isPlayer($client) || ($device = self::deviceFor($client)) === null) {
            return [];
        }

        return ['api_token' => $client->api_token] + self::connection($device, $request);
    }
}
