<?php
declare(strict_types=1);

namespace Pantry;

class PantryClient
{
    public AuthClient $auth;
    public StorageClient $storage;
    private HttpClient $http;

    public function __construct(HttpClient $http)
    {
        $this->http = $http;
        $this->auth = new AuthClient($http);
        $this->storage = new StorageClient($http);
    }

    public function from(string $table): QueryBuilder
    {
        return new QueryBuilder($this->http, $table);
    }

    /**
     * Run one read-only SELECT inside this project's schema (service key
     * only). The anon client refuses locally instead of a round trip.
     */
    public function sql(string $query): array
    {
        if (!$this->http->isServiceKey()) {
            throw new \RuntimeException(
                'sql() requires a service (server) key: use PantryClient::service(...). Never embed it in a browser.'
            );
        }
        $data = $this->http->request('POST', $this->http->projectURL('database', '/sql/query'), ['sql' => $query]);
        return [
            'columns' => $data['columns'] ?? [],
            'rows' => $data['rows'] ?? [],
        ];
    }

    public function channel(string $name): RealtimeChannel
    {
        return new RealtimeChannel($this->http, $name);
    }

    /** Raw escape hatch for service-side administration. */
    public function httpClient(): HttpClient
    {
        return $this->http;
    }

    /** Create a client for browser/server apps with the publishable anon key. */
    public static function create(string $url, ?string $key = null, array $options = []): self
    {
        $options['url'] = $url;
        $options['key'] = $key;
        return new self(new HttpClient($options));
    }

    /** Create a privileged client (service key; never ship to a browser). */
    public static function service(string $url, string $serviceKey, array $options = []): self
    {
        $options['url'] = $url;
        $options['key'] = $serviceKey;
        $options['serviceKey'] = true;
        return new self(new HttpClient($options));
    }
}
