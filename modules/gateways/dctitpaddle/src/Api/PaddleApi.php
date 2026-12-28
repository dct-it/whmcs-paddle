<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Api;

/** The only way to Paddle. Tests put a stand-in here. */
interface PaddleApi
{
    /**
     * @param array|null $body Sent as JSON.
     * @return array The whole answer; the entity or list is in "data".
     * @throws ApiException
     * @throws TransportException
     */
    public function call(string $method, string $path, ?array $body = null): array;
}
