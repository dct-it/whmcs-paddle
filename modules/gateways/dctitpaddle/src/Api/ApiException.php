<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Api;

/** Paddle answered, and the answer is no. */
final class ApiException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        public readonly string $detail,
        public readonly array $fields = [],
        public readonly string $requestId = '',
    ) {
        $problems = array_map(
            static fn (array $field): string => ($field['field'] ?? '') . ': ' . ($field['message'] ?? ''),
            $fields
        );

        parent::__construct(trim($detail . ' ' . implode('; ', $problems)) . ' [' . $errorCode . ']');
    }

    /** The saved ID is of no use any more: deleted, archived, or of another account. */
    public function isStaleReference(): bool
    {
        return $this->status === 404
            || in_array($this->errorCode, ['entity_not_found', 'entity_archived', 'not_found'], true)
            || preg_match('/^(customer|address|business)_.*(not_found|archived|inactive|not_associated|mismatch)/', $this->errorCode) === 1;
    }
}
