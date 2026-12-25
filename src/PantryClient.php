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

    // -- Schema (collections & fields; service key required by the API) ----

    private function collectionsUrl(string $suffix = ''): string
    {
        return $this->http->projectURL('database', '/collections' . $suffix);
    }

    /** List the project's collections with their fields. */
    public function listCollections(): array
    {
        $data = $this->http->request('GET', $this->collectionsUrl());
        return HttpClient::asList($data)['items'];
    }

    /** Fetch one collection (with fields) by name. */
    public function getCollection(string $name): array
    {
        return $this->http->request('GET', $this->collectionsUrl('/' . rawurlencode($name)));
    }

    /** Create a collection. $fields is a list of field arrays such as
     *  ['name' => 'title', 'type' => 'string', 'required' => true]. */
    public function createCollection(string $name, array $fields): array
    {
        return $this->http->request('POST', $this->collectionsUrl(), ['name' => $name, 'fields' => $fields]);
    }

    /** Delete a collection and all of its rows. */
    public function deleteCollection(string $name): void
    {
        $this->http->request('DELETE', $this->collectionsUrl('/' . rawurlencode($name)));
    }

    /** Add one field array to a collection; returns the updated collection. */
    public function addField(string $collection, array $field): array
    {
        return $this->http->request('POST', $this->collectionsUrl('/' . rawurlencode($collection) . '/fields'), $field);
    }

    // -- Row permissions (service key required by the API) -----------------

    private function permissionsUrl(string $collection): string
    {
        return $this->collectionsUrl('/' . rawurlencode($collection) . '/permissions');
    }

    /** List the grants (permissions) of one collection. */
    public function listPermissions(string $collection): array
    {
        $data = $this->http->request('GET', $this->permissionsUrl($collection));
        return HttpClient::asList($data)['items'];
    }

    /**
     * Create or replace one subject's grant on a collection.
     * $permission: ['subject_type' => ..., 'subject_id' => ... (default '*'),
     *               'actions' => [...], 'using' => filter?, 'check' => filter?]
     */
    public function setPermissions(string $collection, array $permission): array
    {
        $permission['subject_id'] = $permission['subject_id'] ?? '*';
        return $this->http->request('PUT', $this->permissionsUrl($collection), $permission);
    }

    /** Remove every grant of one subject. For any/anon/authenticated role
     *  subjects the stored id is '*', which is the default here. */
    public function deletePermissions(string $collection, string $subjectType, string $subjectId = '*'): void
    {
        $this->http->request('DELETE', $this->permissionsUrl($collection), [
            'subject_type' => $subjectType,
            'subject_id' => $subjectId === '' ? '*' : $subjectId,
        ]);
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
