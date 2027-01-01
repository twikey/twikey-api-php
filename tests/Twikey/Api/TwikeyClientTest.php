<?php declare(strict_types=1);

namespace Twikey\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\SimpleCache\CacheInterface;
use Twikey\Api\Exception\TwikeyException;

/**
 * Runs against a mocked http client, so no api key is needed
 */
class TwikeyClientTest extends TestCase
{
    private string $errorLog;

    protected function setUp(): void
    {
        $this->errorLog = (string)ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->errorLog);
    }

    public function testErrorCodeIsPassedOn(): void
    {
        $twikey = $this->client(new MockHandler());
        try {
            $twikey->checkResponse(new Response(400, [], '{"code":"err_no_contract","message":"No contract"}'));
            $this->fail('Expected a TwikeyException');
        } catch (TwikeyException $e) {
            $this->assertSame('err_no_contract', $e->getTwikeyCode());
            $this->assertSame('No contract', $e->getMessage());
        }
    }

    public function testUnreadableErrorBody(): void
    {
        $twikey = $this->client(new MockHandler());
        try {
            $twikey->checkResponse(new Response(400, [], '<html>Bad request</html>'));
            $this->fail('Expected a TwikeyException');
        } catch (TwikeyException $e) {
            $this->assertSame('err_unknown', $e->getTwikeyCode());
            $this->assertSame('General error', $e->getMessage());
        }
    }

    public function testTokenIsSharedThroughCache(): void
    {
        $cache = $this->cache();
        $first = $this->client(new MockHandler([new Response(200, ['Authorization' => 'token-1'])]));
        $first->setTokenCache($cache);
        $this->assertSame('token-1', $first->refreshTokenIfRequired());

        // an empty mock fails on any http call
        $second = $this->client(new MockHandler());
        $second->setTokenCache($cache);
        $this->assertSame('token-1', $second->refreshTokenIfRequired());
    }

    public function testRejectedTokenIsDroppedFromCache(): void
    {
        $twikey = $this->client(new MockHandler([
            new Response(200, ['Authorization' => 'token-1']),
            new Response(401),
            new Response(200, ['Authorization' => 'token-2']),
        ]));
        $twikey->setTokenCache($this->cache());
        $twikey->request('GET', '/creditor/transaction');
        $this->assertSame('token-2', $twikey->refreshTokenIfRequired());
    }

    public function testLogoutDropsCachedToken(): void
    {
        $twikey = $this->client(new MockHandler([
            new Response(200, ['Authorization' => 'token-1']),
            new Response(200),
            new Response(200, ['Authorization' => 'token-2']),
        ]));
        $twikey->setTokenCache($this->cache());
        $twikey->refreshTokenIfRequired();
        $twikey->logout();
        $this->assertSame('token-2', $twikey->refreshTokenIfRequired());
    }

    public function testRequestsAreSentThroughPlainPsr18Client(): void
    {
        // only knows sendRequest, like any non Guzzle client
        $http = new class implements ClientInterface {
            public array $requests = [];

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = $request;
                return new Response(200, ['Authorization' => 'token-1'], '{}');
            }
        };
        $twikey = new Twikey($http, 'api key&', 'https://api.example.com');

        $twikey->document->create(['email' => 'john+doe@example.com', 'firstname' => 'John Doe']);
        $twikey->customer->update(['customerNumber' => 'C1', 'companyName' => 'A & B']);
        $twikey->invoice->create('{"number":"1"}');

        [$login, $create, $update, $invoice] = $http->requests;
        $this->assertSame('POST', $login->getMethod());
        $this->assertSame('apiToken=api+key%26', (string)$login->getBody());
        $this->assertSame('', $login->getHeaderLine('Authorization'));

        $this->assertSame('https://api.example.com/creditor/invite', (string)$create->getUri());
        $this->assertSame('token-1', $create->getHeaderLine('Authorization'));
        $this->assertSame('application/x-www-form-urlencoded', $create->getHeaderLine('Content-Type'));
        $this->assertSame('email=john%2Bdoe%40example.com&firstname=John+Doe', (string)$create->getBody());

        $this->assertSame('PATCH', $update->getMethod());
        $this->assertSame('customerNumber=C1&companyName=A%20%26%20B', $update->getUri()->getQuery());

        $this->assertSame('application/json', $invoice->getHeaderLine('Content-Type'));
        $this->assertSame('{"number":"1"}', (string)$invoice->getBody());
    }

    public function testPassedFactoriesAreUsed(): void
    {
        $request_factory = $this->createMock(RequestFactoryInterface::class);
        $request_factory->expects($this->once())->method('createRequest')
            ->willReturnCallback([new HttpFactory(), 'createRequest']);
        $stream_factory = $this->createMock(StreamFactoryInterface::class);
        $stream_factory->expects($this->once())->method('createStream')
            ->willReturnCallback([new HttpFactory(), 'createStream']);

        $twikey = $this->client(new MockHandler([new Response(200, ['Authorization' => 'token-1'])]));
        $twikey->setFactories($request_factory, $stream_factory);
        $this->assertSame('token-1', $twikey->refreshTokenIfRequired());
    }

    public function testClientThatIsAFactoryIsUsedAsFactory(): void
    {
        $http = new class implements ClientInterface, RequestFactoryInterface, StreamFactoryInterface {
            public int $created = 0;

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new Response(200, ['Authorization' => 'token-1']);
            }

            public function createRequest(string $method, $uri): RequestInterface
            {
                $this->created++;
                return (new HttpFactory())->createRequest($method, $uri);
            }

            public function createStream(string $content = ''): StreamInterface
            {
                return (new HttpFactory())->createStream($content);
            }

            public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
            {
                return (new HttpFactory())->createStreamFromFile($filename, $mode);
            }

            public function createStreamFromResource($resource): StreamInterface
            {
                return (new HttpFactory())->createStreamFromResource($resource);
            }
        };
        $twikey = new Twikey($http, 'api-key');
        $twikey->refreshTokenIfRequired();
        $this->assertSame(1, $http->created);
    }

    public function testUnsupportedRequestOptionIsRefused(): void
    {
        $twikey = $this->client(new MockHandler([new Response(200, ['Authorization' => 'token-1'])]));
        $this->expectException(\InvalidArgumentException::class);
        $twikey->request('POST', '/creditor/invite', ['multipart' => []]);
    }

    private function client(MockHandler $handler): Twikey
    {
        $http = new Client(['handler' => HandlerStack::create($handler), 'http_errors' => false]);
        return new Twikey($http, 'api-key');
    }

    private function cache(): CacheInterface
    {
        $items = [];
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturnCallback(function ($key) use (&$items) {
            return $items[$key] ?? null;
        });
        $cache->method('set')->willReturnCallback(function ($key, $value) use (&$items) {
            $items[$key] = $value;
            return true;
        });
        $cache->method('delete')->willReturnCallback(function ($key) use (&$items) {
            unset($items[$key]);
            return true;
        });
        return $cache;
    }
}
