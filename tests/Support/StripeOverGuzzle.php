<?php

declare(strict_types=1);

namespace Casamiza\Tests\Support;

use GuzzleHttp\ClientInterface as GuzzleClient;
use Stripe\HttpClient\ClientInterface;
use Stripe\Util\Util;

/** Fait passer les appels de la bibliothèque Stripe par le Guzzle des tests (réponses simulées, appels enregistrés). */
final readonly class StripeOverGuzzle implements ClientInterface
{
    public function __construct(private GuzzleClient $http) {}

    /**
     * @param 'delete'|'get'|'post' $method
     * @param string $absUrl
     * @param array<array-key, string> $headers
     * @param array<array-key, mixed> $params
     * @param bool $hasFile
     * @param 'v1'|'v2' $apiMode
     * @param int|null $maxNetworkRetries
     * @return array{string, int, array<string, string>}
     */
    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null): array
    {
        $named = [];
        foreach ($headers as $header) {
            [$name, $value] = explode(':', $header, 2) + [1 => ''];
            $named[$name] = trim($value);
        }
        $encoded = Util::encodeParameters($params);
        $url = $method === 'post' || $encoded === '' ? $absUrl : $absUrl . '?' . $encoded;

        $response = $this->http->request(strtoupper($method), $url, [
            'headers' => $named,
            'body' => $method === 'post' ? $encoded : '',
            'http_errors' => false,
        ]);

        return [(string) $response->getBody(), $response->getStatusCode(), []];
    }
}
