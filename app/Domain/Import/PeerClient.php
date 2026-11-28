<?php

namespace App\Domain\Import;

use App\Models\Peer;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** Talks to another ReMoment server: its info, the handshake, and the admin library-export API. */
class PeerClient
{
    public function __construct(private string $url, private ?string $token = null) {}

    public static function for(Peer $peer): self
    {
        return new self($peer->url, $peer->token);
    }

    /** @return array<string, mixed> the other server's `GET /api/info` */
    public function info(): array
    {
        return $this->http()->get('/api/info')->throw()->json();
    }

    /** @return array{id: string, secret: string} */
    public function requestAccess(string $name): array
    {
        return $this->http()->post('/api/peer-requests', ['name' => $name])->throw()->json();
    }

    /** @return array{status: string, token?: ?string} */
    public function poll(string $requestId, string $secret): array
    {
        return $this->http()->withHeaders(['X-Peer-Secret' => $secret])->get('/api/peer-requests/'.$requestId)->throw()->json();
    }

    /** @return array<string, mixed> */
    public function manifest(): array
    {
        return $this->http()->get('/api/admin/library-export/manifest')->throw()->json('data');
    }

    /** @return array{data: list<array<string, mixed>>, next_cursor: int|null} */
    public function tracks(int $cursor, int $limit = 200, bool $embeddings = false): array
    {
        return $this->http()->get('/api/admin/library-export/tracks', ['cursor' => $cursor, 'limit' => $limit, 'embeddings' => $embeddings ? 1 : 0])->throw()->json();
    }

    /** @return array<string, mixed>|null */
    public function track(int $id): ?array
    {
        $response = $this->http()->get('/api/admin/library-export/tracks/'.$id);

        return $response->successful() ? $response->json('data') : null;
    }

    /** The address of a file of the other server, from a record's relative `file.stream`. */
    public function streamUrl(string $path): string
    {
        return rtrim($this->url, '/').'/'.ltrim($path, '/');
    }

    private function http(): PendingRequest
    {
        $request = Http::baseUrl(rtrim($this->url, '/'))->acceptJson()->timeout(30);

        return $this->token ? $request->withToken($this->token) : $request;
    }
}
