<?php declare(strict_types=1);

namespace Twikey\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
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
