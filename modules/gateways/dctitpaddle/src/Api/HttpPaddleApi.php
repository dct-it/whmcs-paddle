<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Api;

use DCTIT\Paddle\Config\Settings;
use DCTIT\Paddle\Support\Logger;

final class HttpPaddleApi implements PaddleApi
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Logger $logger,
    ) {
    }

    public function call(string $method, string $path, ?array $body = null): array
    {
        [$status, $answer, $retryAfter] = $this->send($method, $path, $body);

        // Too many requests: Paddle did nothing yet, so sending it again is safe.
        if ($status === 429 && $retryAfter <= 3) {
            sleep(max(1, $retryAfter));
            [$status, $answer] = $this->send($method, $path, $body);
        }

        if ($status >= 200 && $status < 300) {
            return $answer;
        }

        if ($status >= 500 || !isset($answer['error'])) {
            throw new TransportException('Paddle answered with status ' . $status . '.');
        }

        throw new ApiException(
            $status,
            (string) ($answer['error']['code'] ?? 'unknown'),
            (string) ($answer['error']['detail'] ?? ''),
            (array) ($answer['error']['errors'] ?? []),
            (string) ($answer['meta']['request_id'] ?? ''),
        );
    }

    /** @return array{0:int,1:array,2:int} */
    private function send(string $method, string $path, ?array $body): array
    {
        if ($this->settings->apiKey() === '') {
            throw new TransportException('The Paddle API key is not set.');
        }

        $retryAfter = 0;
        $headers    = [
            'Authorization: Bearer ' . $this->settings->apiKey(),
            'Paddle-Version: 1',
            'Accept: application/json',
        ];

        $curl = curl_init($this->settings->apiBase() . $path);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 25,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($_, string $line) use (&$retryAfter): int {
                if (stripos($line, 'retry-after:') === 0) {
                    $retryAfter = (int) trim(substr($line, 12));
                }

                return strlen($line);
            },
        ]);

        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }

        curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);

        $raw    = curl_exec($curl);
        $error  = curl_error($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        $answer = is_string($raw) ? json_decode($raw, true) : null;
        $this->logger->api($method . ' ' . $path, $body ?? '', $raw === false ? $error : ($answer ?? $raw));

        if ($raw === false) {
            throw new TransportException('Could not reach Paddle: ' . $error);
        }

        return [$status, is_array($answer) ? $answer : [], $retryAfter];
    }
}
