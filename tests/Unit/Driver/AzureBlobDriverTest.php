<?php
declare(strict_types=1);

namespace MonkeysLegion\Files\Tests\Unit\Driver;

use MonkeysLegion\Files\Driver\AzureBlobDriver;
use MonkeysLegion\Files\Exception\StorageException;
use MonkeysLegion\Files\Visibility;
use MonkeysLegion\HttpClient\Contracts\TransportInterface;
use MonkeysLegion\HttpClient\DTO\HttpResponse;
use MonkeysLegion\HttpClient\DTO\RequestContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The last test needs a storage emulator:
 * AZURE_TEST_CONNECTION="UseDevelopmentStorage=true" vendor/bin/phpunit
 */
final class AzureBlobDriverTest extends TestCase implements TransportInterface
{
    private const string CONNECTION = 'DefaultEndpointsProtocol=https;AccountName=acme;AccountKey=c2VjcmV0;EndpointSuffix=core.windows.net';

    /** @var list<RequestContext> */
    private array $sent = [];

    /** @var list<HttpResponse> */
    private array $answers = [];

    protected function tearDown(): void
    {
        putenv('IDENTITY_ENDPOINT');
        putenv('IDENTITY_HEADER');
    }

    public function send(RequestContext $request): HttpResponse
    {
        $this->sent[] = $request;

        return array_shift($this->answers) ?? throw new \LogicException('Unexpected request');
    }

    public function testPutSignsTheRequestAndEncodesTheName(): void
    {
        $this->answers = [new HttpResponse(201, '')];

        $this->assertTrue($this->driver()->put('a folder/ñ#1.txt', 'hello'));

        $request = $this->sent[0];
        $this->assertSame('https://acme.blob.core.windows.net/files/a%20folder/%C3%B1%231.txt', $request->url);
        $this->assertSame('hello', $request->body);
        $this->assertSame('text/plain', $request->headers['Content-Type']);
        $this->assertStringStartsWith('SharedKey acme:', $request->headers['Authorization']);
    }

    public function testAMissingFile(): void
    {
        $empty = new HttpResponse(200, '<EnumerationResults><Blobs/><NextMarker/></EnumerationResults>');
        $this->answers = [new HttpResponse(404, ''), new HttpResponse(404, ''), $empty, $empty, new HttpResponse(404, '')];
        $driver = $this->driver();

        $this->assertNull($driver->get('x'));
        $this->assertNull($driver->getStream('x'));
        $this->assertFalse($driver->exists('x'));
        $this->assertNull($driver->size('x'));
        $this->assertTrue($driver->delete('x'));
    }

    public function testListsEveryPage(): void
    {
        $page = static fn(string $name, string $next): HttpResponse => new HttpResponse(
            200,
            "\xEF\xBB\xBF<?xml version=\"1.0\"?><EnumerationResults><Blobs><Blob><Name>{$name}</Name></Blob><BlobPrefix><Name>dir/{$next}/</Name></BlobPrefix></Blobs><NextMarker>{$next}</NextMarker></EnumerationResults>",
        );
        $this->answers = [$page('a', 'more'), $page('b', '')];

        $this->assertSame(['a', 'b'], $this->driver()->files());
        $this->assertStringContainsString('marker=more', $this->sent[1]->url);
    }

    public function testMoveWaitsUntilASlowCopyEnds(): void
    {
        $this->answers = [
            new HttpResponse(202, '', ['x-ms-copy-status' => 'pending']),
            new HttpResponse(206, '', ['x-ms-copy-status' => 'success']),
            new HttpResponse(202, ''),
        ];

        $this->assertTrue($this->driver()->move('a', 'b'));
        $this->assertSame(['PUT', 'GET', 'DELETE'], array_map(static fn(RequestContext $r): string => $r->method->value, $this->sent));
    }

    public function testMoveKeepsTheSourceWhenTheCopyFails(): void
    {
        $this->answers = [new HttpResponse(202, '', ['x-ms-copy-status' => 'failed'])];

        try {
            $this->driver()->move('a', 'b');
            $this->fail('The copy failed');
        } catch (StorageException) {
            $this->assertCount(1, $this->sent);
        }
    }

    public function testErrorsAreNotReportedAsAMissingFile(): void
    {
        $this->answers = [new HttpResponse(403, '', ['x-ms-error-code' => 'AuthenticationFailed'])];

        $this->expectExceptionMessage('Azure list failed: 403 AuthenticationFailed');
        $this->driver()->exists('x');
    }

    public function testManagedIdentitySignsInOnceAndSendsTheToken(): void
    {
        putenv('IDENTITY_ENDPOINT=http://localhost:42356/msi/token');
        putenv('IDENTITY_HEADER=header-secret');
        $this->answers = [
            new HttpResponse(200, (string) json_encode(['access_token' => 'abc', 'expires_on' => (string) (time() + 3600)])),
            new HttpResponse(200, 'one'),
            new HttpResponse(200, 'two'),
        ];
        $driver = $this->driver('', ['endpoint' => 'https://acme.blob.core.windows.net/', 'client_id' => 'my-app']);

        $this->assertSame('one', $driver->get('1'));
        $this->assertSame('two', $driver->get('2'));

        [$signIn, $first, $second] = $this->sent;
        $this->assertStringContainsString('client_id=my-app', $signIn->url);
        $this->assertSame('header-secret', $signIn->headers['X-IDENTITY-HEADER']);
        $this->assertSame('Bearer abc', $first->headers['Authorization']);
        $this->assertSame('Bearer abc', $second->headers['Authorization']);
        $this->assertSame('https://acme.blob.core.windows.net/files/2', $second->url);
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('badSettings')]
    public function testRefusesIncompleteSettings(string $connection, array $options): void
    {
        $this->expectException(StorageException::class);
        $this->driver($connection, $options)->get('x');
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function badSettings(): iterable
    {
        yield 'nothing' => ['', []];
        yield 'token over plain http' => ['', ['endpoint' => 'http://acme.test']];
        yield 'no key' => ['AccountName=acme', []];
        yield 'no identity' => ['', ['endpoint' => 'https://acme.test']];
    }

    public function testSharedAccessSignatureStaysOutOfErrors(): void
    {
        $driver = $this->driver('BlobEndpoint=https://acme.test;SharedAccessSignature=?sv=1&sig=hidden-sig');

        try {
            $driver->get('x');
            $this->fail('No answer was prepared');
        } catch (StorageException $e) {
            $this->assertSame('https://acme.test/files/x?sv=1&sig=hidden-sig', $this->sent[0]->url);
            $this->assertStringNotContainsString('hidden-sig', (string) $e);
        }
    }

    public function testEmulator(): void
    {
        $connection = getenv('AZURE_TEST_CONNECTION');

        if (!is_string($connection) || $connection === '') {
            $this->markTestSkipped('Set AZURE_TEST_CONNECTION to test with an emulator.');
        }

        $container = getenv('AZURE_TEST_CONTAINER') ?: 'files-test';
        $disk      = new AzureBlobDriver($connection, $container, 'run-' . bin2hex(random_bytes(4)));

        try {
            $disk->put('empty.txt', '');
            $disk->put('docs/ñ & #1.txt', 'hello');
            $disk->put('docs/deep/2.txt', 'two', ['content_type' => 'text/markdown']);
            $disk->makeDirectory('docs/none');

            $this->assertSame('', $disk->get('empty.txt'));
            $this->assertSame(0, $disk->size('empty.txt'));
            $this->assertSame('hello', $disk->get('docs/ñ & #1.txt'));
            $this->assertSame(5, $disk->size('docs/ñ & #1.txt'));
            $this->assertSame('text/markdown', $disk->mimeType('docs/deep/2.txt'));
            $this->assertEqualsWithDelta(time(), $disk->lastModified('docs/deep/2.txt'), 60);
            $this->assertFalse($disk->exists('docs/deep/2'));
            $this->assertNull($disk->get('missing'));
            $this->assertSame(Visibility::Private, $disk->visibility('empty.txt'));

            $this->assertSame(['docs/ñ & #1.txt'], $disk->files('docs'));
            $this->assertEqualsCanonicalizing(['docs/ñ & #1.txt', 'docs/deep/2.txt'], $disk->files('docs', true));
            $this->assertEqualsCanonicalizing(['docs/deep', 'docs/none'], $disk->directories('docs'));

            $disk->move('docs/ñ & #1.txt', 'moved.txt');
            $this->assertFalse($disk->exists('docs/ñ & #1.txt'));

            $later = new \DateTimeImmutable('+5 minutes');
            $this->assertSame('hello', file_get_contents($disk->temporaryUrl('moved.txt', $later)));
            $this->assertFalse(@file_get_contents($disk->url('moved.txt')));

            $upload = stream_context_create(['http' => [
                'method'  => 'PUT',
                'header'  => "x-ms-blob-type: BlockBlob\r\nContent-Type: text/plain",
                'content' => 'direct',
            ]]);
            $this->assertNotFalse(file_get_contents($disk->presignedUploadUrl('direct ñ.txt', $later), false, $upload));
            $this->assertSame('direct', $disk->get('direct ñ.txt'));

            $signature = substr((string) parse_url($disk->temporaryUrl('moved.txt', $later), PHP_URL_QUERY), 0);
            $endpoint  = substr($disk->url(''), 0, (int) strpos($disk->url(''), "/{$container}/"));
            $limited   = new AzureBlobDriver("BlobEndpoint={$endpoint};SharedAccessSignature={$signature}", $container);
            $this->assertSame('hello', $limited->get(substr($disk->url('moved.txt'), strlen("{$endpoint}/{$container}/"))));
        } finally {
            $disk->deleteDirectory('');
            foreach ($disk->files('', true) as $file) {
                $disk->delete($file);
            }
        }

        $this->assertSame([], $disk->files('', true));
    }

    /** @param array<string, mixed> $options */
    private function driver(string $connection = self::CONNECTION, array $options = []): AzureBlobDriver
    {
        return new AzureBlobDriver($connection, 'files', options: $options, transport: $this);
    }
}
