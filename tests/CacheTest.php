<?php
/**
 * Slim Framework (https://www.slimframework.com)
 *
 * @license https://github.com/slimphp/Slim-HttpCache/blob/master/LICENSE.md (MIT License)
 */

declare(strict_types=1);

namespace Slim\HttpCache\Tests;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\HttpCache\Cache;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

use function gmdate;
use function time;

class CacheTest extends TestCase
{
    public function requestFactory(): ServerRequestInterface
    {
        $serverRequestFactory = new ServerRequestFactory();

        return $serverRequestFactory->createServerRequest('GET', 'https://example.com:443/foo/bar?abc=123');
    }

    protected function createResponse(): ResponseInterface
    {
        $responseFactory = new ResponseFactory();

        return $responseFactory->createResponse();
    }

    /**
     * Create a request handler that simply assigns the $request that it receives to a public property
     * of the returned response, so that we can then inspect that request.
     *
     * @param ResponseInterface|null $response
     *
     * @return RequestHandlerInterface
     */
    protected function createRequestHandler(?ResponseInterface $response): RequestHandlerInterface
    {
        $response = $response ?? $this->createResponse();

        return new class($response) implements RequestHandlerInterface {
            private $response;

            public function __construct(ResponseInterface $response)
            {
                $this->response = $response;
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };
    }

    public function testCacheControlHeader()
    {
        $cache = $this->createCache('public', 86400, false, false);
        $req = $this->requestFactory();

        $res = $cache->process($req, $this->createRequestHandler(null));

        $cacheControl = $res->getHeaderLine('Cache-Control');

        $this->assertEquals('public, max-age=86400', $cacheControl);
    }

    public function testCacheControlHeaderWithMustRevalidate()
    {
        $cache = $this->createCache('private', 86400, true, false);
        $req = $this->requestFactory();

        $res = $cache->process($req, $this->createRequestHandler(null));

        $cacheControl = $res->getHeaderLine('Cache-Control');

        $this->assertEquals('private, max-age=86400, must-revalidate', $cacheControl);
    }

    public function testCacheControlHeaderWithZeroMaxAge()
    {
        $cache = $this->createCache('private', 0, false, false);
        $req = $this->requestFactory();

        $res = $cache->process($req, $this->createRequestHandler(null));

        $cacheControl = $res->getHeaderLine('Cache-Control');

        $this->assertEquals('private, no-cache', $cacheControl);
    }

    public function testCacheControlHeaderDoesNotOverrideExistingHeader()
    {
        $cache =  $this->createCache('public', 86400, false, false);
        $req = $this->requestFactory();

        $res = $this->createResponse()->withHeader('Cache-Control', 'no-cache,no-store');
        $res = $cache->process($req, $this->createRequestHandler($res));

        $cacheControl = $res->getHeaderLine('Cache-Control');

        $this->assertEquals('no-cache,no-store', $cacheControl);
    }

    public function testLastModifiedWithCacheHit()
    {
        $now = time();
        $lastModified = gmdate('D, d M Y H:i:s T', $now + 86400);
        $ifModifiedSince = gmdate('D, d M Y H:i:s T', $now + 86400);
        $cache =  $this->createCache('public', 86400, false, false);

        $req = $this->requestFactory()->withHeader('If-Modified-Since', $ifModifiedSince);

        $res = $this->createResponse()->withHeader('Last-Modified', $lastModified);
        $res->getBody()->write('payload data');
        $res = $cache->process($req, $this->createRequestHandler($res));

        $this->assertEquals(304, $res->getStatusCode());
        self::assertSame('payload data', (string) $res->getBody());
    }

    public function testLastModifiedWithCacheHitAndNewerDate()
    {
        $now = time();
        $lastModified = gmdate('D, d M Y H:i:s T', $now + 86400);
        $ifModifiedSince = gmdate('D, d M Y H:i:s T', $now + 172800); // <-- Newer date
        $cache = $this->createCache('public', 86400, false, false);
        $req = $this->requestFactory()->withHeader('If-Modified-Since', $ifModifiedSince);

        $res = $this->createResponse()->withHeader('Last-Modified', $lastModified);
        $res = $cache->process($req, $this->createRequestHandler($res));

        $this->assertEquals(304, $res->getStatusCode());
    }

    public function testLastModifiedWithCacheHitAndOlderDate()
    {
        $now = time();
        $lastModified = gmdate('D, d M Y H:i:s T', $now + 86400);
        $ifModifiedSince = gmdate('D, d M Y H:i:s T', $now); // <-- Older date
        $cache =  $this->createCache('public', 86400, false, false);
        $req = $this->requestFactory()->withHeader('If-Modified-Since', $ifModifiedSince);

        $res = $this->createResponse()->withHeader('Last-Modified', $lastModified);
        $res = $cache->process($req, $this->createRequestHandler($res));

        $this->assertEquals(200, $res->getStatusCode());
    }

    public function testLastModifiedWithCacheMiss()
    {
        $now = time();
        $lastModified = gmdate('D, d M Y H:i:s T', $now + 86400);
        $ifModifiedSince = gmdate('D, d M Y H:i:s T', $now - 86400);
        $cache = $this->createCache('public', 86400, false, false);
        $req = $this->requestFactory()->withHeader('If-Modified-Since', $ifModifiedSince);

        $res = $this->createResponse()->withHeader('Last-Modified', $lastModified);
        $res = $cache->process($req, $this->createRequestHandler($res));

        $this->assertEquals(200, $res->getStatusCode());
    }

    public function testETagWithCacheHit()
    {
        $etag = 'abc';
        $ifNoneMatch = 'abc';
        $cache =  $this->createCache('public', 86400, false, false);
        $req = $this->requestFactory()->withHeader('If-None-Match', $ifNoneMatch);

        $res = $this->createResponse()->withHeader('Etag', $etag);
        $res->getBody()->write('payload data');
        $res = $cache->process($req, $this->createRequestHandler($res));

        $this->assertEquals(304, $res->getStatusCode());
        self::assertSame('payload data', (string) $res->getBody());
    }

    public function testETagWithCacheMiss()
    {
        $etag = 'abc';
        $ifNoneMatch = 'xyz';
        $cache =  $this->createCache('public', 86400, false, false);
        $req = $this->requestFactory()->withHeader('If-None-Match', $ifNoneMatch);

        $res = $this->createResponse()->withHeader('Etag', $etag);
        $res = $cache->process($req, $this->createRequestHandler($res));

        $this->assertEquals(200, $res->getStatusCode());
    }

    public function testETagReturnsNoBodyOnCacheHitWhenAStreamFactoryIsProvided(): void
    {
        $etag = 'abc';
        $cache =  $this->createCache('private', 86400, false, true);
        $req = $this->requestFactory()->withHeader('If-None-Match', $etag);

        $res = $this->createResponse()->withHeader('Etag', $etag);
        $res->getBody()->write('payload data');
        $res = $cache->process($req, $this->createRequestHandler($res));

        self::assertSame(304, $res->getStatusCode());
        self::assertSame('', (string) $res->getBody());
    }

    public function testLastModifiedReturnsNoBodyOnCacheHitWhenAStreamFactoryIsProvided(): void
    {
        $now = time() + 86400;
        $lastModified = gmdate('D, d M Y H:i:s T', $now);
        $ifModifiedSince = gmdate('D, d M Y H:i:s T', $now);
        $cache = $this->createCache('private', 86400, false, true);

        $req = $this->requestFactory()->withHeader('If-Modified-Since', $ifModifiedSince);
        $res = $this->createResponse()->withHeader('Last-Modified', $lastModified);
        $res->getBody()->write('payload data');

        $res = $cache->process($req, $this->createRequestHandler($res));

        self::assertEquals(304, $res->getStatusCode());
        self::assertSame('', (string) $res->getBody());
    }

    private function createCache(string $type, int $maxAge, bool $mustRevalidate, bool $withStreamFactory): Cache
    {
        $streamFactory = $withStreamFactory ? new StreamFactory() : null;
        return new Cache($type, $maxAge, $mustRevalidate, $streamFactory);
    }

    public function testETagWithCacheMissIgnoresIfModifiedSince(): void
    {
        $now = gmdate('D, d M Y H:i:s') . ' GMT';
        $cache = $this->createCache('public', 86400, false, false);
        $req = $this->requestFactory()
            ->withHeader('If-None-Match', '"old"')
            ->withHeader('If-Modified-Since', $now);

        // Changed again within the second of the last modification.
        $res = $this->createResponse()
            ->withHeader('ETag', '"new"')
            ->withHeader('Last-Modified', $now);
        $res = $cache->process($req, $this->createRequestHandler($res));

        $this->assertEquals(200, $res->getStatusCode());
    }
}
