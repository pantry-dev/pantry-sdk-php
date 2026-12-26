<?php
declare(strict_types=1);

namespace Pantry;

/**
 * A realtime channel (Supabase-shaped), backed by SSE.
 *
 *   $channel = $client->channel('tasks-live')
 *       ->on('INSERT', 'tasks', fn($p) => print_r($p['record'] ?? null))
 *       ->subscribe();
 */
class RealtimeChannel
{
    private HttpClient $http;
    private string $name;
    /** @var array<string,array<int,callable>> */
    private array $handlers = [];

    public function __construct(HttpClient $http, string $name)
    {
        $this->http = $http;
        $this->name = $name;
    }

    public function on(string $event, string $table, callable $cb): self
    {
        $key = $table . '|' . $event;
        $this->handlers[$key] = $this->handlers[$key] ?? [];
        $this->handlers[$key][] = $cb;
        return $this;
    }

    private function dispatch(array $payload): void
    {
        foreach ($this->handlers as $key => $cbs) {
            [$table, $event] = explode('|', $key, 2) + [1 => '*'];
            if ($table !== '' && $table !== '*' && $table !== ($payload['table'] ?? null)) {
                continue;
            }
            if ($event !== '' && $event !== '*' && $event !== ($payload['type'] ?? null)) {
                continue;
            }
            foreach ($cbs as $cb) {
                $cb($payload);
            }
        }
    }

    /**
     * Block and dispatch events until the stream closes. Register handlers
     * with on() first, or pass a single callable that receives every payload.
     */
    public function subscribe(?callable $all = null): self
    {
        foreach ($this->stream() as $payload) {
            if ($all !== null) {
                $all($payload);
            }
            $this->dispatch($payload);
        }
        return $this;
    }

    /** @return \Generator<array<string,mixed>> */
    public function stream(): \Generator
    {
        $first = array_key_first($this->handlers) ?? ($this->name . '|*');
        [$table, $event] = explode('|', $first, 2) + [1 => '*'];
        if ($table === '' || $table === '*') {
            $table = $this->name;
        }
        $params = ['table' => $table];
        if ($event !== '' && $event !== '*') {
            $params['event'] = $event;
        }
        // Headers are the primary credential transport; the query fallback
        // keeps behaviour identical to the other SDKs. The server only
        // honours a client key from the query string.
        $apiKey = $this->http->apiKeyValue();
        $token = $this->http->accessTokenValue();
        if ($apiKey !== null && $apiKey !== '') {
            $params['key'] = $apiKey;
        }
        if ($token !== null && $token !== '') {
            $params['access_token'] = $token;
        }
        $url = $this->http->projectURL('realtime', '/subscribe') . '?' . http_build_query($params);
        $lines = ['Accept: text/event-stream'];
        if ($apiKey !== null && $apiKey !== '') {
            $lines[] = 'X-Pantry-Key: ' . $apiKey;
        }
        if ($token !== null && $token !== '') {
            $lines[] = 'Authorization: Bearer ' . $token;
        }
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'header' => implode("\r\n", $lines), 'ignore_errors' => true, 'timeout' => 0]]);
        $fp = @fopen($url, 'r', false, $ctx);
        if ($fp === false) {
            throw new PantryError('realtime: could not open SSE stream', 0);
        }
        $dataLines = [];
        while (!feof($fp)) {
            $line = fgets($fp);
            if ($line === false) {
                break;
            }
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                if ($dataLines !== []) {
                    $decoded = json_decode(implode("\n", $dataLines), true);
                    $dataLines = [];
                    if (is_array($decoded)) {
                        yield $decoded;
                    }
                }
                continue;
            }
            if (strpos($line, 'data:') === 0) {
                $dataLines[] = trim(substr($line, 5));
            }
        }
        if ($dataLines !== []) {
            $decoded = json_decode(implode("\n", $dataLines), true);
            if (is_array($decoded)) {
                yield $decoded;
            }
        }
        fclose($fp);
    }

    public function send(string $event, array $payload = []): void
    {
        $this->http->request('POST', $this->http->projectURL('realtime', '/broadcast'), [
            'channel' => $this->name,
            'event' => $event,
            'payload' => $payload,
        ]);
    }

    public function presence(): array
    {
        $data = $this->http->request('GET', $this->http->projectURL('realtime', '/presence?channel=' . rawurlencode($this->name)));
        return $data['presence'] ?? [];
    }

    public function unsubscribe(): void
    {
        $this->handlers = [];
    }
}
