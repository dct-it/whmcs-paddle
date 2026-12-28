<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Api;

/** No usable answer from Paddle. What happened there is unknown, so never treat this as a refusal. */
final class TransportException extends \RuntimeException
{
}
