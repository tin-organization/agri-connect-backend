<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * An expected refusal in moderation (blocking, reports; Phase 5, backend plan §3.10), rendered as
 * { success: false, error, message, code, ...extra } with the given HTTP status.
 * Not logged: these are normal answers, not faults.
 */
class ModerationException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly string $errorCode,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    public function report(): void
    {
        // Expected outcome: nothing to log.
    }

    public function render(): JsonResponse
    {
        return response()->json(array_merge([
            'success' => false,
            'error' => $this->getMessage(),
            'message' => $this->getMessage(),
            'code' => $this->errorCode,
        ], $this->extra), $this->status);
    }
}
