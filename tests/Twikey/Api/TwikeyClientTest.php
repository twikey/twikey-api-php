<?php declare(strict_types=1);

namespace Twikey\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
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

    private function client(MockHandler $handler): Twikey
    {
        $http = new Client(['handler' => HandlerStack::create($handler), 'http_errors' => false]);
        return new Twikey($http, 'api-key');
    }
}
