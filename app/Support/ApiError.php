<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Domain error with a stable machine-readable code. Rendered as:
 * {"status":"failed","error_code":"SERVICE_INACTIVE","message":"..."}
 */
class ApiError extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        public readonly array $context = [],
    ) {
        parent::__construct($message);
    }

    public static function make(string $code, string $message, int $http = 422, array $context = []): self
    {
        return new self($code, $message, $http, $context);
    }

    public function toResponse(): JsonResponse
    {
        $body = ['status' => 'failed', 'error_code' => $this->errorCode, 'message' => $this->getMessage()];
        if ($this->context) {
            $body['details'] = $this->context;
        }
        return response()->json($body, $this->httpStatus);
    }
}
