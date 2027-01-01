<?php
declare(strict_types=1);

namespace MonkeysLegion\Files\Driver;

use MonkeysLegion\Files\Contracts\CloudStorageInterface;
use MonkeysLegion\Files\Exception\StorageException;
use MonkeysLegion\Files\Visibility;
use MonkeysLegion\HttpClient\Contracts\TransportInterface;
use MonkeysLegion\HttpClient\DTO\ClientConfig;
use MonkeysLegion\HttpClient\DTO\HttpResponse;
use MonkeysLegion\HttpClient\DTO\RequestContext;
use MonkeysLegion\HttpClient\Enum\HttpMethod;
use MonkeysLegion\HttpClient\Transport\CurlTransport;

/**
 * MonkeysLegion Framework — Files Package
 *
 * Azure Blob Storage driver. It calls the storage REST API directly and signs in with:
 *  - a connection string that has an account key or a shared access signature, or
 *  - the managed identity of an Azure Container App, App Service or Function,
 *    when the connection string is empty and the `endpoint` option is set.
 *
 * Signed URLs need an account key.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final class AzureBlobDriver implements CloudStorageInterface
{
    private const string API_VERSION = '2021-12-02';

    /** @var array{endpoint: string, account: string, key: string, sas: string}|null */
    private ?array $connection = null;

    /** @var array{value: string, expires: int}|null */
    private ?array $token = null;

    private ?TransportInterface $transport;

    public function __construct(
        private readonly string $connectionString,
        private readonly string $container,
        private readonly string $prefix = '',
        private readonly Visibility $defaultVisibility = Visibility::Private,
        /** @var array<string, mixed> url: public address, endpoint: account address, client_id: user-assigned identity */
        private readonly array $options = [],
        ?TransportInterface $transport = null,
    ) {
        $this->transport = $transport;
    }

    // ── Write Operations ─────────────────────────────────────────

    public function put(string $path, string $contents, array $options = []): bool
    {
        $type = $options['content_type'] ?? $this->detectMimeFromContents($contents);

        $this->expect('put', $this->send(HttpMethod::PUT, $this->prefixedPath($path), headers: [
            'Content-Type'   => is_string($type) ? $type : 'application/octet-stream',
            'x-ms-blob-type' => 'BlockBlob',
        ], body: $contents), 201);

        return true;
    }

    public function putStream(string $path, mixed $stream, array $options = []): bool
    {
        if (!is_resource($stream)) {
            throw new StorageException('Invalid stream provided');
        }

        $contents = stream_get_contents($stream);

        if ($contents === false) {
            throw new StorageException('Failed to read stream');
        }

        return $this->put($path, $contents, $options);
    }

    public function append(string $path, string $contents): bool
    {
        $existing = $this->get($path) ?? '';

        return $this->put($path, $existing . $contents);
    }

    public function prepend(string $path, string $contents): bool
    {
        $existing = $this->get($path) ?? '';

        return $this->put($path, $contents . $existing);
    }

    // ── Read Operations ──────────────────────────────────────────

    public function get(string $path): ?string
    {
        $response = $this->send(HttpMethod::GET, $this->prefixedPath($path));

        if ($response->statusCode === 404) {
            return null;
        }

        $this->expect('get', $response, 200);

        return $response->body;
    }

    public function getStream(string $path): mixed
    {
        $contents = $this->get($path);

        if ($contents === null) {
            return null;
        }

        $stream = fopen('php://temp', 'r+b');

        if ($stream === false) {
            throw new StorageException('Failed to open a temporary stream');
        }

        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }

    // ── Delete Operations ────────────────────────────────────────

    public function delete(string $path): bool
    {
        $this->deleteBlob($this->prefixedPath($path));

        return true;
    }

    // ── Metadata ─────────────────────────────────────────────────

    public function exists(string $path): bool
    {
        return $this->properties($path) !== null;
    }

    public function size(string $path): ?int
    {
        return $this->properties($path)['size'] ?? null;
    }

    public function mimeType(string $path): ?string
    {
        return $this->properties($path)['type'] ?? null;
    }

    public function lastModified(string $path): ?int
    {
        return $this->properties($path)['modified'] ?? null;
    }

    public function checksum(string $path, string $algo = 'sha256'): ?string
    {
        $contents = $this->get($path);

        return $contents !== null ? hash($algo, $contents) : null;
    }

    // ── Visibility ───────────────────────────────────────────────

    public function visibility(string $path): ?Visibility
    {
        $response = $this->send(HttpMethod::GET, '', ['restype' => 'container']);

        if ($response->statusCode === 404) {
            return null;
        }

        $this->expect('visibility', $response, 200);

        return $response->header('x-ms-blob-public-access') !== null
            ? Visibility::Public
            : Visibility::Private;
    }

    public function setVisibility(string $path, Visibility $visibility): void
    {
        // Azure visibility is container-level, not per-blob
        // This is a no-op for individual files — use SAS tokens for access control
    }

    // ── Copy / Move ──────────────────────────────────────────────

    public function copy(string $source, string $destination): bool
    {
        $target = $this->prefixedPath($destination);
        $from   = $this->blobUrl($this->prefixedPath($source));
        $sas    = $this->connection()['sas'];

        $response = $this->send(HttpMethod::PUT, $target, headers: [
            'x-ms-copy-source' => $sas === '' ? $from : "{$from}?{$sas}",
        ]);
        $this->expect('copy', $response, 202);

        // Azure may finish a large copy later. move() deletes the source, so wait for the end.
        $deadline = time() + 300;

        while ($response->header('x-ms-copy-status') === 'pending') {
            if (time() >= $deadline) {
                throw new StorageException("Azure copy of {$source} did not finish in 5 minutes");
            }

            usleep(500_000);
            $response = $this->send(HttpMethod::GET, $target, headers: ['x-ms-range' => 'bytes=0-0']);
            $this->expect('copy', $response, 206);
        }

        if ($response->header('x-ms-copy-status') !== 'success') {
            throw new StorageException("Azure copy of {$source} failed");
        }

        return true;
    }

    public function move(string $source, string $destination): bool
    {
        if ($this->copy($source, $destination)) {
            return $this->delete($source);
        }

        return false;
    }

    // ── Directory Operations ─────────────────────────────────────

    public function url(string $path): string
    {
        $key = $this->prefixedPath($path);
        $url = $this->options['url'] ?? null;

        return is_string($url) && $url !== ''
            ? rtrim($url, '/') . '/' . $this->container . '/' . self::encodeKey($key)
            : $this->blobUrl($key);
    }

    public function files(string $directory = '', bool $recursive = false): array
    {
        $files = [];

        foreach ($this->list($this->directoryPrefix($directory), $recursive ? '' : '/') as $entry) {
            // A name that ends in "/" is the marker of a directory.
            if (!$entry['directory'] && !str_ends_with($entry['name'], '/')) {
                $files[] = $this->stripPrefix($entry['name']);
            }
        }

        return $files;
    }

    public function directories(string $directory = '', bool $recursive = false): array
    {
        $dirs = [];

        foreach ($this->list($this->directoryPrefix($directory), '/') as $entry) {
            if ($entry['directory']) {
                $dirs[] = rtrim($this->stripPrefix($entry['name']), '/');
            }
        }

        return $dirs;
    }

    public function makeDirectory(string $path): bool
    {
        // Azure Blob has no real directories — store a zero-byte marker
        return $this->put(rtrim($path, '/') . '/', '');
    }

    public function deleteDirectory(string $path): bool
    {
        foreach ($this->list($this->prefixedPath(rtrim($path, '/')) . '/', '') as $entry) {
            $this->deleteBlob($entry['name']);
        }

        return true;
    }

    // ── Cloud-Specific (SAS) ─────────────────────────────────────

    public function temporaryUrl(
        string $path,
        \DateTimeInterface $expiration,
        array $options = [],
    ): string {
        return $this->signedUrl($path, 'r', $expiration);
    }

    /**
     * The client sends the file with PUT and the header `x-ms-blob-type: BlockBlob`.
     */
    public function presignedUploadUrl(
        string $path,
        \DateTimeInterface $expiration,
        array $options = [],
    ): string {
        return $this->signedUrl($path, 'cw', $expiration);
    }

    // ── Driver Identity ──────────────────────────────────────────

    public function getDriver(): string
    {
        return 'azure';
    }

    // ── Requests ─────────────────────────────────────────────────

    /**
     * @param string                $key     Blob name, or an empty string for the container
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    private function send(
        HttpMethod $method,
        string $key,
        array $query = [],
        array $headers = [],
        ?string $body = null,
    ): HttpResponse {
        $connection = $this->connection();
        $url        = $this->blobUrl($key);
        $headers   += ['x-ms-date' => gmdate('D, d M Y H:i:s') . ' GMT', 'x-ms-version' => self::API_VERSION];
        $search     = http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        if ($method === HttpMethod::PUT) {
            // Without a body cURL sends no Content-Length, which Azure requires.
            $body ??= '';
            // cURL adds a type of its own when there is none, which breaks the signature.
            $headers += ['Content-Type' => 'application/octet-stream'];
        }

        if ($connection['key'] !== '') {
            $headers['Authorization'] = $this->sharedKey($method, $url, $query, $headers, strlen($body ?? ''));
        } elseif ($connection['sas'] !== '') {
            $search = ltrim("{$search}&{$connection['sas']}", '&');
        } else {
            $headers['Authorization'] = 'Bearer ' . $this->identityToken();
        }

        return $this->request(new RequestContext($method, $search === '' ? $url : "{$url}?{$search}", $headers, $body));
    }

    private function request(RequestContext $request): HttpResponse
    {
        $this->transport ??= new CurlTransport(new ClientConfig(timeout: 300, maxRedirects: 0));

        try {
            return $this->transport->send($request);
        } catch (\Throwable $e) {
            // The original message can hold the full URL, and with it a shared access signature.
            throw new StorageException('Azure storage could not be reached (' . $e::class . ')', $e->getCode());
        }
    }

    private function expect(string $operation, HttpResponse $response, int $status): void
    {
        if ($response->statusCode !== $status) {
            $code = $response->header('x-ms-error-code') ?? '';

            throw new StorageException(rtrim("Azure {$operation} failed: {$response->statusCode} {$code}"));
        }
    }

    private function deleteBlob(string $key): void
    {
        $response = $this->send(HttpMethod::DELETE, $key);

        if ($response->statusCode !== 404) {
            $this->expect('delete', $response, 202);
        }
    }

    /**
     * @return array{name: string, directory: bool, size: int, type: string, modified: int}|null
     */
    private function properties(string $path): ?array
    {
        $key = $this->prefixedPath($path);

        // Names come in order, so the exact name is the first one that starts with it.
        foreach ($this->list($key, '', 1) as $entry) {
            return $entry['name'] === $key ? $entry : null;
        }

        return null;
    }

    /**
     * @return \Generator<int, array{name: string, directory: bool, size: int, type: string, modified: int}>
     */
    private function list(string $prefix, string $delimiter, int $pageSize = 5000): \Generator
    {
        $marker = '';

        do {
            $response = $this->send(HttpMethod::GET, '', array_filter([
                'restype'    => 'container',
                'comp'       => 'list',
                'prefix'     => $prefix,
                'delimiter'  => $delimiter,
                'marker'     => $marker,
                'maxresults' => (string) $pageSize,
            ], static fn(string $value): bool => $value !== ''));

            if ($response->statusCode === 404) {
                return;
            }

            $this->expect('list', $response, 200);
            // The answer starts with a byte order mark.
            $xml = @simplexml_load_string(preg_replace('/^\xEF\xBB\xBF/', '', $response->body) ?? '');

            if ($xml === false) {
                throw new StorageException('Azure list failed: the answer is not valid XML');
            }

            foreach ($xml->Blobs->children() ?? [] as $kind => $item) {
                $name = (string) $item->Name;

                yield [
                    'name'      => (string) $item->Name['Encoded'] === 'true' ? rawurldecode($name) : $name,
                    'directory' => $kind === 'BlobPrefix',
                    'size'      => (int) (string) $item->Properties->{'Content-Length'},
                    'type'      => (string) $item->Properties->{'Content-Type'},
                    'modified'  => (int) strtotime((string) $item->Properties->{'Last-Modified'}),
                ];
            }

            $marker = (string) $xml->NextMarker;
        } while ($marker !== '');
    }

    // ── Sign-in ──────────────────────────────────────────────────

    /**
     * @return array{endpoint: string, account: string, key: string, sas: string}
     */
    private function connection(): array
    {
        return $this->connection ??= $this->readConnection();
    }

    /**
     * @return array{endpoint: string, account: string, key: string, sas: string}
     */
    private function readConnection(): array
    {
        if ($this->connectionString === '') {
            $endpoint = $this->options['endpoint'] ?? null;

            if (!is_string($endpoint) || !str_starts_with($endpoint, 'https://')) {
                throw new StorageException('Azure storage needs a connection string, or an https endpoint to use the managed identity');
            }

            return ['endpoint' => rtrim($endpoint, '/'), 'account' => '', 'key' => '', 'sas' => ''];
        }

        $parts = [];

        foreach (explode(';', $this->connectionString) as $part) {
            [$name, $value] = explode('=', $part, 2) + [1 => ''];
            $parts[strtolower(trim($name))] = trim($value);
        }

        if (($parts['usedevelopmentstorage'] ?? '') === 'true') {
            // The public account of the local emulator.
            $parts += [
                'accountname'  => 'devstoreaccount1',
                'accountkey'   => 'Eby8vdM02xNOcqFlqUwJPLlmEtlCDXJ1OUzFT50uSRZ6IFsuFq2UVErCz4I6tq/K1SZFPTOtr/KBHBeksoGMGw==',
                'blobendpoint' => 'http://127.0.0.1:10000/devstoreaccount1',
            ];
        }

        $account  = $parts['accountname'] ?? '';
        $endpoint = $parts['blobendpoint'] ?? '';

        if ($endpoint === '' && $account !== '') {
            $endpoint = sprintf(
                '%s://%s.blob.%s',
                $parts['defaultendpointsprotocol'] ?? 'https',
                $account,
                $parts['endpointsuffix'] ?? 'core.windows.net',
            );
        }

        $key = $parts['accountkey'] ?? '';
        $sas = ltrim($parts['sharedaccesssignature'] ?? '', '?');

        if ($endpoint === '' || ($key === '' && $sas === '') || ($key !== '' && $account === '')) {
            throw new StorageException(
                'The Azure connection string needs AccountName and AccountKey, or BlobEndpoint and SharedAccessSignature',
            );
        }

        return ['endpoint' => rtrim($endpoint, '/'), 'account' => $account, 'key' => $key, 'sas' => $sas];
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    private function sharedKey(HttpMethod $method, string $url, array $query, array $headers, int $length): string
    {
        $own = array_filter($headers, static fn(string $name): bool => str_starts_with($name, 'x-ms-'), ARRAY_FILTER_USE_KEY);
        ksort($own);
        ksort($query);
        $account = $this->connection()['account'];

        $lines = [
            $method->value,
            '', // Content-Encoding
            '', // Content-Language
            $length === 0 ? '' : (string) $length,
            '', // Content-MD5
            $headers['Content-Type'] ?? '',
            '', // Date, sent as x-ms-date
            '', '', '', '', // Conditions
            '', // Range, sent as x-ms-range
        ];

        foreach ($own as $name => $value) {
            $lines[] = "{$name}:{$value}";
        }

        $lines[] = "/{$account}" . parse_url($url, PHP_URL_PATH);

        foreach ($query as $name => $value) {
            $lines[] = "{$name}:{$value}";
        }

        return "SharedKey {$account}:" . $this->sign(implode("\n", $lines));
    }

    private function sign(string $text): string
    {
        $key = base64_decode($this->connection()['key'], true);

        if ($key === false) {
            throw new StorageException('The Azure account key is not valid base64');
        }

        return base64_encode(hash_hmac('sha256', $text, $key, true));
    }

    /** Asks the address that Azure gives to every app with an identity. */
    private function identityToken(): string
    {
        if ($this->token !== null && $this->token['expires'] > time() + 300) {
            return $this->token['value'];
        }

        $endpoint = getenv('IDENTITY_ENDPOINT');
        $secret   = getenv('IDENTITY_HEADER');

        if (!is_string($endpoint) || $endpoint === '' || !is_string($secret)) {
            throw new StorageException('This app has no managed identity. Set a connection string instead');
        }

        $query  = ['resource' => 'https://storage.azure.com/', 'api-version' => '2019-08-01'];
        $client = $this->options['client_id'] ?? null;

        if (is_string($client) && $client !== '') {
            $query['client_id'] = $client;
        }

        $response = $this->request(new RequestContext(
            HttpMethod::GET,
            $endpoint . '?' . http_build_query($query),
            ['X-IDENTITY-HEADER' => $secret],
        ));
        $this->expect('sign-in', $response, 200);

        $data  = json_decode($response->body, true);
        $value = is_array($data) ? $data['access_token'] ?? null : null;

        if (!is_array($data) || !is_string($value)) {
            throw new StorageException('Azure sign-in failed: the identity service gave no token');
        }

        $expires     = $data['expires_on'] ?? 0;
        $this->token = ['value' => $value, 'expires' => is_numeric($expires) ? (int) $expires : 0];

        return $value;
    }

    /**
     * @param string $permissions SAS permissions: r=read, c=create, w=write, d=delete
     */
    private function signedUrl(string $path, string $permissions, \DateTimeInterface $expiration): string
    {
        ['endpoint' => $endpoint, 'account' => $account, 'key' => $key] = $this->connection();

        if ($key === '') {
            throw new StorageException('Signed Azure URLs need a connection string with an account key');
        }

        $expires  = gmdate('Y-m-d\TH:i:s\Z', $expiration->getTimestamp());
        $protocol = str_starts_with($endpoint, 'https://') ? 'https' : 'https,http';
        $resource = "/blob/{$account}/{$this->container}/{$this->prefixedPath($path)}";

        $signature = $this->sign(implode("\n", [
            $permissions, '', $expires, $resource,
            '', // Stored access policy
            '', // IP range
            $protocol, self::API_VERSION,
            'b', // The resource is a blob
            '', '', // Snapshot and encryption scope
            '', '', '', '', '', // Response headers
        ]));

        return $this->url($path) . '?' . http_build_query([
            'sv'  => self::API_VERSION,
            'spr' => $protocol,
            'se'  => $expires,
            'sr'  => 'b',
            'sp'  => $permissions,
            'sig' => $signature,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    // ── Paths ────────────────────────────────────────────────────

    private function blobUrl(string $key): string
    {
        $url = $this->connection()['endpoint'] . '/' . $this->container;

        return $key === '' ? $url : $url . '/' . self::encodeKey($key);
    }

    private static function encodeKey(string $key): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $key)));
    }

    private function directoryPrefix(string $directory): string
    {
        $prefix = $this->prefixedPath($directory);

        return $prefix === '' || str_ends_with($prefix, '/') ? $prefix : $prefix . '/';
    }

    private function prefixedPath(string $path): string
    {
        $path = ltrim($path, '/');

        return $this->prefix !== '' ? rtrim($this->prefix, '/') . '/' . $path : $path;
    }

    private function stripPrefix(string $key): string
    {
        if ($this->prefix !== '' && str_starts_with($key, $this->prefix)) {
            return ltrim(substr($key, strlen(rtrim($this->prefix, '/'))), '/');
        }

        return $key;
    }

    private function detectMimeFromContents(string $contents): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime  = $finfo->buffer($contents);

        return $mime !== false ? $mime : 'application/octet-stream';
    }
}
