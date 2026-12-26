<?php
declare(strict_types=1);

namespace Pantry;

/**
 * HTTP plumbing: project-URL parsing and the {request_id,status,data|error}
 * envelope. The transport callable is injectable for tests:
 *   fn(string $method, string $url, array $headers, ?string $body): array{0:int,1:string}
 * returning [status, rawBody].
 */
class HttpClient
{
    public string $baseUrl;
    public string $projectPath;
    private ?string $apiKey;
    /** @var string|callable|null */
    private $accessToken;
    /** @var callable|null */
    public $onToken;
    private bool $serviceKeyFlag;
    /** @var callable */
    private $transport;

    /**
     * @param array{url?:string,key?:?string,projectID?:?string,projectPath?:?string,accessToken?:mixed,onToken?:?callable,serviceKey?:bool,transport?:?callable} $options
     */
    public function __construct(array $options = [])
    {
        $trimmed = rtrim((string)($options['url'] ?? ''), '/');
        if (preg_match('#^(.*?)(\/v1\/projects\/[^/]+)\/?$#', $trimmed, $m)) {
            $this->baseUrl = $m[1];
            $this->projectPath = $m[2];
        } else {
            $this->baseUrl = $trimmed;
            $pid = $options['projectID'] ?? null;
            if ($pid === null || $pid === '') {
                if (preg_match('#/projects/([^/]+)#', $trimmed, $mm)) {
                    $pid = $mm[1];
                }
            }
            if ($pid === null || $pid === '') {
                throw new \InvalidArgumentException(
                    'PantryClient: pass a project URL like `https://host/v1/projects/<projectID>` or set projectID'
                );
            }
            $this->projectPath = $options['projectPath'] ?? ('/v1/projects/' . $pid);
        }
        if (!empty($options['projectPath'])) {
            $this->projectPath = rtrim((string)$options['projectPath'], '/');
        }
        $this->apiKey = $options['key'] ?? null;
        $this->accessToken = $options['accessToken'] ?? null;
        $this->onToken = $options['onToken'] ?? null;
        $this->serviceKeyFlag = (bool)($options['serviceKey'] ?? false);
        $this->transport = $options['transport'] ?? static function (string $method, string $url, array $headers, ?string $body): array {
            $lines = [];
            foreach ($headers as $k => $v) {
                $lines[] = $k . ': ' . $v;
            }
            $ctx = stream_context_create(['http' => [
                'method' => $method,
                'header' => implode("\r\n", $lines),
                'content' => $body ?? '',
                'ignore_errors' => true,
                'timeout' => 30,
            ]]);
            $raw = @file_get_contents($url, false, $ctx);
            $status = 0;
            foreach ($http_response_header ?? [] as $h) {
                if (preg_match('#^HTTP/\S+ (\d+)#', $h, $sm)) {
                    $status = (int)$sm[1];
                }
            }
            return [$status, $raw === false ? '' : $raw];
        };
    }

    public function isServiceKey(): bool
    {
        return $this->serviceKeyFlag;
    }

    public function urlFor(string $path): string
    {
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }
        return $this->baseUrl . $path;
    }

    public function projectURL(string $module, string $suffix = ''): string
    {
        return $this->urlFor($this->projectPath . '/' . $module . $suffix);
    }

    private function token(): ?string
    {
        if (is_callable($this->accessToken)) {
            $v = ($this->accessToken)();
            return $v === null ? null : (string)$v;
        }
        return $this->accessToken === null ? null : (string)$this->accessToken;
    }

    /** The configured API key, for transports such as SSE query fallback. */
    public function apiKeyValue(): ?string
    {
        return $this->apiKey;
    }

    /** The current access token, for transports such as SSE query fallback. */
    public function accessTokenValue(): ?string
    {
        return $this->token();
    }

    /**
     * @param mixed $body array|string|null — arrays are JSON-encoded.
     * @return mixed decoded `data`, or raw string when $raw is true.
     */
    public function request(string $method, string $url, $body = null, array $headers = [], bool $raw = false)
    {
        $hdrs = $headers;
        if ($this->apiKey !== null && !isset($hdrs['X-Pantry-Key'])) {
            $hdrs['X-Pantry-Key'] = $this->apiKey;
        }
        $tok = $this->token();
        if ($tok !== null && $tok !== '' && !isset($hdrs['Authorization'])) {
            $hdrs['Authorization'] = 'Bearer ' . $tok;
        }
        $data = null;
        if ($body !== null) {
            if (is_string($body)) {
                $data = $body;
            } elseif (is_array($body)) {
                if (!isset($hdrs['Content-Type'])) {
                    $hdrs['Content-Type'] = 'application/json';
                }
                $data = json_encode($body);
            } else {
                $data = (string)$body;
            }
        }
        [$status, $payload] = ($this->transport)($method, $url, $hdrs, $data);
        if ($raw) {
            if ($status < 200 || $status >= 300) {
                throw new PantryError("request failed ({$status})", $status);
            }
            return $payload;
        }
        $parsed = null;
        if (trim((string)$payload) !== '') {
            $decoded = json_decode((string)$payload, true);
            $parsed = is_array($decoded) ? $decoded : null;
        }
        if ($status < 200 || $status >= 300 || ($parsed !== null && ($parsed['status'] ?? null) === 'error')) {
            $message = $parsed['error']['message'] ?? "request failed ({$status})";
            $code = $parsed['error']['code'] ?? null;
            throw new PantryError((string)$message, $status, $code !== null ? (string)$code : null, $parsed['request_id'] ?? null);
        }
        return $parsed['data'] ?? null;
    }

    public function blob(string $method, string $url): string
    {
        return (string)$this->request($method, $url, null, [], true);
    }

    public static function storagePath(string $bucket, ?string $objectPath = null): string
    {
        $base = '/buckets/' . rawurlencode($bucket);
        if ($objectPath === null || $objectPath === '') {
            return $base;
        }
        $segs = array_map(static fn($s) => rawurlencode($s), explode('/', $objectPath));
        return $base . '/objects/' . implode('/', $segs);
    }

    public static function encodeQuery(array $params): string
    {
        $pairs = [];
        foreach ($params as $k => $v) {
            if ($v !== null) {
                $pairs[$k] = (string)$v;
            }
        }
        if ($pairs === []) {
            return '';
        }
        return '?' . http_build_query($pairs);
    }

    /** @param mixed $data */
    public static function asList($data): array
    {
        if (is_array($data) && array_is_list($data)) {
            return ['items' => $data, 'total' => count($data), 'limit' => count($data), 'offset' => 0];
        }
        if (is_array($data) && isset($data['items'])) {
            return $data;
        }
        return ['items' => [], 'total' => 0, 'limit' => 0, 'offset' => 0];
    }
}
