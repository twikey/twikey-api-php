<?php
declare(strict_types=1);

namespace Twikey\Api;

use Exception;
use InvalidArgumentException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\SimpleCache\CacheInterface;
use Twikey\Api\Exception\TwikeyException;
use Twikey\Api\Gateway\CollectionGateway;
use Twikey\Api\Gateway\CustomerGateway;
use Twikey\Api\Gateway\DocumentGateway;
use Twikey\Api\Gateway\InvoiceGateway;
use Twikey\Api\Gateway\LinkGateway;
use Twikey\Api\Gateway\RefundGateway;
use Twikey\Api\Gateway\TransactionGateway;
use Twikey\Api\Gateway\SubscriptionGateway;

class Twikey
{
    const VERSION = '0.5.0';
    const DEBUG = false;
    private const TOKEN_TTL = 82800; // 23 h

    private string $lang = 'en';
    private string $endpoint;
    private string $user_agent;
    private string $salt = 'own';
    private string $api_key;
    private ?string $priv_key;
    private int $lastLogin = 0;
    private ?string $apitoken = null;
    private ?CacheInterface $token_cache = null;
    private ?RequestFactoryInterface $request_factory = null;
    private ?StreamFactoryInterface $stream_factory = null;

    public DocumentGateway $document;
    public TransactionGateway $transaction;
    public LinkGateway $link;
    public InvoiceGateway $invoice;
    public RefundGateway $refund;
    public CollectionGateway $collection;
    public CustomerGateway $customer;
    public SubscriptionGateway $subscription;

    /**
     * @var ClientInterface
     */
    private ClientInterface $http_client;

    public function __construct(ClientInterface $http_client, string $api_key,
                                string $base_url = "https://api.twikey.com",
                                string $user_agent = "twikey-php/v" . Twikey::VERSION,
                                string $priv_key = "")
    {
        $this->http_client = $http_client;
        $this->endpoint = $base_url;
        $this->api_key = trim($api_key);
        $this->priv_key = trim($priv_key);
        $this->user_agent = trim($user_agent);
        $this->document = new DocumentGateway($this);
        $this->transaction = new TransactionGateway($this);
        $this->link = new LinkGateway($this);
        $this->invoice = new InvoiceGateway($this);
        $this->refund = new RefundGateway($this);
        $this->collection = new CollectionGateway($this);
        $this->customer = new CustomerGateway($this);
        $this->subscription = new SubscriptionGateway($this);
    }

    /**
     * PSR-17 factories used to build the requests. Only needed when the http client isn't a factory itself
     * and Guzzle isn't installed.
     */
    public function setFactories(RequestFactoryInterface $request_factory, StreamFactoryInterface $stream_factory): void
    {
        $this->request_factory = $request_factory;
        $this->stream_factory = $stream_factory;
    }

    /**
     * Share the session token between processes/requests, so not every one of them has to log in again.
     * Any PSR-16 cache will do. The token grants access to your account, so use a private cache.
     */
    public function setTokenCache(CacheInterface $cache): void
    {
        $this->token_cache = $cache;
    }

    /**
     * @throws TwikeyException
     */
    public static function validateSignature(string $website_key, string $documentNumber, string $status, string $token, string $signature): bool
    {
        $payload = sprintf("%s/%s", $documentNumber, $status);
        if ($token != "") {
            $payload = sprintf("%s/%s/%s", $documentNumber, $status, $token);
        }
        $calculated = strtoupper(hash_hmac('sha256', $payload, $website_key));
        if (!hash_equals($calculated, $signature)) {
            error_log("Invalid signature : expected=" . $calculated . ' was=' . $signature, 0);
            throw new TwikeyException('Invalid signature','err_not_authorised');
        }
        return true;
    }

    /**
     * @param $queryString $_SERVER['QUERY_STRING']
     * @param $signatureHeader $_SERVER['HTTP_X_SIGNATURE']
     */
    public static function validateWebhook(string $apikey, string $queryString, string $signatureHeader): bool
    {
        $calculated = strtoupper(hash_hmac('sha256', urldecode($queryString), $apikey));
        return hash_equals($calculated, $signatureHeader);
    }


    public function ping() : bool
    {
        try
        {
            $this->refreshTokenIfRequired();
            return true;
        }
        catch (Exception|ClientExceptionInterface $e){
            return false;
        }
    }

    /**
     * Refreshes login token if required
     * @throws TwikeyException
     * @throws ClientExceptionInterface
     */
    public function refreshTokenIfRequired($force = false) : string
    {
        if (!$force) {
            if ($this->isTokenValid()) {
                return $this->apitoken;
            }
            $this->loadCachedToken();
            if ($this->isTokenValid()) {
                return $this->apitoken;
            }
        }

        $options['headers'] = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/x-www-form-urlencoded',
            "User-Agent" => $this->user_agent,
            "Accept-Language" => $this->lang
        ];
        $options['form_params'] = [
            "apiToken" => $this->api_key
        ];
        if ($this->priv_key != "") {
            $otp = $this->calcOtp($this->priv_key);
            $options['form_params']["otp"] = $otp;
        }

        $response = $this->send('POST', $this->endpoint . '/creditor', $options);
        if (count($response->getHeader("Authorization")) == 1) {
            $this->apitoken = $response->getHeader("Authorization")[0];
            $this->lastLogin = time();
            if ($this->token_cache !== null) {
                // keep the login time, so a process picking up the token doesn't extend its lifetime
                $this->token_cache->set($this->tokenCacheKey(), ['token' => $this->apitoken, 'time' => $this->lastLogin], self::TOKEN_TTL);
            }
            return $this->apitoken;
        } else if (count($response->getHeader("Apierror")) == 1) {
            $this->forgetToken();
            throw new TwikeyException($response->getHeader("Apierror")[0]);
        } else {
            throw new TwikeyException("General Twikey exception : " . $response->getReasonPhrase());
        }
    }

    /**
     * Explicit logout
     * @throws TwikeyException
     * @throws ClientExceptionInterface
     */
    public function logout()
    {
        if (!$this->isTokenValid()) {
            $this->loadCachedToken();
        }
        $options['headers'] = [
            "User-Agent" => $this->user_agent,
            "Accept-Language" => $this->lang
        ];
        if ($this->apitoken !== null) {
            $options['headers']["Authorization"] = $this->apitoken;
        }
        $response = $this->send('GET', $this->endpoint . '/creditor', $options);
        $this->forgetToken();
        if ($response->getStatusCode() >= 400) {
            throw new TwikeyException($response->getReasonPhrase());
        }
    }

    private function isTokenValid(): bool
    {
        return $this->apitoken !== null && (time() - $this->lastLogin) < self::TOKEN_TTL;
    }

    private function loadCachedToken(): void
    {
        if ($this->token_cache === null) {
            return;
        }
        $cached = $this->token_cache->get($this->tokenCacheKey());
        if (is_array($cached) && isset($cached['token'], $cached['time'])) {
            $this->apitoken = $cached['token'];
            $this->lastLogin = $cached['time'];
        }
    }

    private function forgetToken(): void
    {
        $this->apitoken = null;
        $this->lastLogin = 0;
        if ($this->token_cache !== null) {
            $this->token_cache->delete($this->tokenCacheKey());
        }
    }

    private function tokenCacheKey(): string
    {
        // unique per account and environment, without exposing the api key
        return 'twikey_token_' . sha1($this->endpoint . '|' . $this->api_key);
    }

    private function calcOtp ($priv_key) : string {
        $secret = $this->salt . hex2bin($priv_key);
        $len=8;
        $ctr = (int)floor(time() / 30);

        $binctr = pack ('NNC*', $ctr>>32, $ctr & 0xFFFFFFFF);
        $hash = hash_hmac ("sha256", $binctr, $secret);
        // This is where hashing stops and truncation begins
        $ofs = 2*hexdec (substr ($hash, 39, 1));
        $int = hexdec (substr ($hash, $ofs, 8)) & 0x7FFFFFFF;
        $pin = substr ("".$int, -$len);
        return str_pad ($pin, $len, "0", STR_PAD_LEFT);
    }

    /**
     * @param string $method
     * @param string $uri
     * @param array $options supports 'headers', 'query', 'form_params' and 'body'
     * @return ResponseInterface
     * @throws ClientExceptionInterface
     * @throws TwikeyException
     */
    public function request(string $method, string $uri = '', array $options = []): ResponseInterface
    {
        $fulluri = sprintf("%s%s", $this->endpoint, $uri);
        $headers = $options['headers'] ?? [];
        $headers = array_merge([
            'Accept' => 'application/json',
            'Content-Type' => 'application/x-www-form-urlencoded',
            "User-Agent" => $this->user_agent,
            "Accept-Language" => $this->lang,
            "Authorization" => $this->refreshTokenIfRequired()
        ], $headers);
        $options['headers'] = $headers;
        $response = $this->send($method, $fulluri, $options);
        if (in_array($response->getStatusCode(), [401, 403], true)) {
            // the token may have been revoked, don't keep handing it out for the rest of its lifetime
            $this->forgetToken();
        }
        return $response;
    }

    /**
     * @throws TwikeyException
     */
    private function resolveFactories(): void
    {
        if ($this->request_factory !== null) {
            return;
        }
        if ($this->http_client instanceof RequestFactoryInterface && $this->http_client instanceof StreamFactoryInterface) {
            $this->setFactories($this->http_client, $this->http_client);
        } else if (class_exists(\GuzzleHttp\Psr7\HttpFactory::class)) {
            $factory = new \GuzzleHttp\Psr7\HttpFactory();
            $this->setFactories($factory, $factory);
        } else {
            throw new TwikeyException("No PSR-17 factories available, pass them using Twikey::setFactories()");
        }
    }

    /**
     * Turns the options into a PSR-7 request, so any PSR-18 client can send it
     * @throws ClientExceptionInterface
     * @throws TwikeyException
     */
    private function send(string $method, string $uri, array $options): ResponseInterface
    {
        $unsupported = array_diff(array_keys($options), ['headers', 'query', 'form_params', 'body']);
        if ($unsupported) {
            // fail loudly instead of silently sending an incomplete request
            throw new InvalidArgumentException('Unsupported request options: ' . implode(', ', $unsupported));
        }

        $this->resolveFactories();
        $request = $this->request_factory->createRequest($method, $uri);
        if (isset($options['query'])) {
            $query = http_build_query($options['query'], '', '&', PHP_QUERY_RFC3986);
            $request = $request->withUri($request->getUri()->withQuery($query));
        }
        foreach ($options['headers'] ?? [] as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        $body = $options['body'] ?? null;
        if (isset($options['form_params'])) {
            $body = http_build_query($options['form_params'], '', '&');
        }
        if ($body !== null) {
            $request = $request->withBody($this->stream_factory->createStream($body));
        }

        return $this->http_client->sendRequest($request);
    }

    /**
     * @throws TwikeyException
     */
    public function checkResponse($response, $context = "No context") : ?string
    {
        if ($response) {
            $http_code = $response->getStatusCode();
            $server_output = (string)$response->getBody();
            if ($http_code == 400) { // normal user error
                $jsonError = json_decode($server_output);
                if (isset($jsonError->code, $jsonError->message)) {
                    $twikeyCode = (string)$jsonError->code;
                    $translatedError = (string)$jsonError->message;
                    error_log(sprintf("%s : Error = %s: %s [%d]", $context, $twikeyCode, $translatedError, $http_code), 0);
                } else {
                    $twikeyCode = "err_unknown";
                    $translatedError = "General error";
                    error_log(sprintf("%s : Error = %s [%d]", $context, $server_output, $http_code), 0);
                }
                throw new TwikeyException($translatedError, $twikeyCode);
            } else if ($http_code > 400) {
                error_log(sprintf("%s : Error = %s (%s)", $context, $server_output, $this->endpoint), 0);
                throw new TwikeyException("General error");
            }
            if (self::DEBUG) {
                error_log(sprintf("Response %s : %s", $context, $server_output), 0);
            }
            return $server_output;
        }
        error_log(sprintf("Weird response %s : %s", $context, $response), 0);
        return null;
    }
}
