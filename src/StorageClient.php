<?php
declare(strict_types=1);

namespace Pantry;

class StorageClient
{
    private HttpClient $http;

    public function __construct(HttpClient $http)
    {
        $this->http = $http;
    }

    public function from(string $bucket): BucketClient
    {
        return new BucketClient($this->http, $bucket);
    }

    public function listBuckets(): array
    {
        $data = $this->http->request('GET', $this->http->projectURL('storage', '/buckets'));
        return $data['items'] ?? [];
    }

    public function createBucket(string $name, array $opts = []): array
    {
        $body = ['name' => $name];
        if (isset($opts['maxFileMB'])) {
            $body['max_file_mb'] = $opts['maxFileMB'];
        }
        if (isset($opts['public'])) {
            $body['public'] = $opts['public'];
        }
        if (isset($opts['allowedMimes'])) {
            $body['allowed_mimes'] = $opts['allowedMimes'];
        }
        $data = $this->http->request('POST', $this->http->projectURL('storage', '/buckets'), $body);
        return is_array($data) ? $data : [];
    }

    public function updateBucket(string $name, array $patch): array
    {
        $body = [];
        if (isset($patch['name'])) {
            $body['name'] = $patch['name'];
        }
        if (isset($patch['maxFileMB'])) {
            $body['max_file_mb'] = $patch['maxFileMB'];
        }
        if (isset($patch['public'])) {
            $body['public'] = $patch['public'];
        }
        if (isset($patch['allowedMimes'])) {
            $body['allowed_mimes'] = $patch['allowedMimes'];
        }
        $data = $this->http->request('PATCH', $this->http->projectURL('storage', '/buckets/' . rawurlencode($name)), $body);
        return is_array($data) ? $data : [];
    }
}

class BucketClient
{
    private HttpClient $http;
    private string $bucket;

    public function __construct(HttpClient $http, string $bucket)
    {
        $this->http = $http;
        $this->bucket = $bucket;
    }

    private function url(string $path): string
    {
        return $this->http->projectURL('storage', $path);
    }

    private function objectURL(string $path): string
    {
        return $this->url(HttpClient::storagePath($this->bucket, $path));
    }

    public function list(string $prefix = '', array $opts = []): array
    {
        $data = $this->http->request('GET', $this->url(HttpClient::storagePath($this->bucket)) . HttpClient::encodeQuery([
            'prefix' => $prefix !== '' ? $prefix : null,
            'limit' => $opts['limit'] ?? null,
            'offset' => $opts['offset'] ?? null,
        ]));
        return is_array($data) ? $data : [];
    }

    public function upload(string $path, string $data, ?string $contentType = null): array
    {
        $headers = [];
        if ($contentType !== null) {
            $headers['Content-Type'] = $contentType;
        }
        $result = $this->http->request('PUT', $this->objectURL($path), $data, $headers);
        return is_array($result) ? $result : [];
    }

    public function download(string $path): string
    {
        return $this->http->blob('GET', $this->objectURL($path));
    }

    public function remove(string $path): void
    {
        $this->http->request('DELETE', $this->objectURL($path));
    }

    public function move(string $from, string $to): array
    {
        $data = $this->http->request('PATCH', $this->objectURL($from), ['path' => $to]);
        return is_array($data) ? $data : [];
    }

    public function signedUrl(string $path, int $expiresIn = 3600): array
    {
        $data = $this->http->request('POST', $this->url('/buckets/' . rawurlencode($this->bucket) . '/signed-url'), [
            'path' => $path,
            'expires_in' => $expiresIn,
        ]);
        $signed = $data['signed_url'] ?? $data['url'] ?? '';
        if ($signed !== '' && strpos((string)$signed, 'http') !== 0) {
            $signed = $this->http->baseUrl . $signed;
        }
        $exp = $data['expires_at'] ?? 0;
        return [
            'signedUrl' => $signed,
            'signed_url' => $signed,
            'path' => $data['path'] ?? $path,
            'expiresAt' => is_numeric($exp) ? (int)$exp : 0,
            'expires_at' => is_numeric($exp) ? (int)$exp : 0,
        ];
    }
}
