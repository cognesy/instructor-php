<?php declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Errors;

use Cognesy\Http\Data\HttpResponse;
use Cognesy\Http\Exceptions\HttpRequestException;
use Cognesy\Polyglot\Inference\Exceptions\ProviderAuthenticationException;
use Cognesy\Polyglot\Inference\Exceptions\ProviderInvalidRequestException;
use Cognesy\Polyglot\Inference\Exceptions\ProviderQuotaExceededException;
use Cognesy\Polyglot\Inference\Exceptions\ProviderRateLimitException;
use Cognesy\Polyglot\Inference\Exceptions\ProviderTransientException;
use Cognesy\Polyglot\Inference\Exceptions\ProviderException;
use Cognesy\Polyglot\Support\Redaction\SensitiveDataRedactor;

final class ProviderErrorClassifier
{
    public static function fromHttpResponse(HttpResponse $response): ProviderException {
        $status = $response->statusCode();
        $payload = self::decodeJson(self::safeBody($response));
        [$type, $message] = self::extractErrorDetails($payload);

        return self::classify(
            status: $status,
            type: $type,
            message: $message,
            payload: $payload
        );
    }

    public static function fromHttpException(HttpRequestException $error): ProviderException {
        $response = $error->getResponse();
        $status = $error->getStatusCode() ?? $response?->statusCode();
        $payload = match (true) {
            $response instanceof HttpResponse => self::decodeJson(self::safeBodyFromResponse($response)),
            default => null,
        };
        [$type, $payloadMessage] = self::extractErrorDetails($payload);

        $message = match (true) {
            $payloadMessage !== '' && $payloadMessage !== 'Provider error' => $payloadMessage,
            default => self::sanitizedHttpExceptionMessage($error),
        };

        if ($status === null && $error->isRetriable()) {
            return new ProviderTransientException($message, null, $payload);
        }

        return self::classify(
            status: $status,
            type: $type,
            message: $message,
            payload: $payload
        );
    }

    /**
     * Whether a decoded payload reports a failure: a non-empty top-level `error`, or an event
     * typed `error`. Providers also send `error: null` on healthy chunks, which is not one.
     *
     * @param array<array-key,mixed> $payload
     */
    public static function isErrorPayload(array $payload): bool {
        return !empty($payload['error']) || ($payload['type'] ?? null) === 'error';
    }

    /**
     * Classifies an error the provider sent inside a stream. The HTTP status was already 200
     * by then, so the kind is read from the error's own type and code. An error that names no
     * known kind is transient: the provider had accepted the request and started answering it.
     *
     * @param array<array-key,mixed> $payload
     */
    public static function fromStreamPayload(array $payload): ProviderException {
        [$type, $message] = self::extractErrorDetails($payload);
        $error = match (true) {
            is_array($payload['error'] ?? null) => $payload['error'],
            default => $payload,
        };
        $code = $error['code'] ?? null;

        return self::classify(
            status: self::httpErrorStatus($code),
            type: implode(' ', array_filter([$type, $code], is_string(...))),
            message: $message,
            payload: $payload,
            requestWasAccepted: true,
        );
    }

    private static function httpErrorStatus(mixed $code): ?int {
        return match (true) {
            !is_numeric($code) => null,
            (int) $code >= 400 && (int) $code <= 599 => (int) $code,
            default => null,
        };
    }

    private static function sanitizedHttpExceptionMessage(HttpRequestException $error): string {
        $request = $error->getRequest();
        if ($request === null) {
            return $error->getMessage();
        }

        return SensitiveDataRedactor::redactUrlInText($error->getMessage(), $request->url());
    }

    private static function classify(
        ?int $status,
        ?string $type,
        string $message,
        ?array $payload,
        bool $requestWasAccepted = false,
    ): ProviderException {
        $normalized = strtolower((string) $type);

        if ($status === 429 || str_contains($normalized, 'rate_limit')) {
            return new ProviderRateLimitException($message, $status, $payload);
        }

        if (str_contains($normalized, 'insufficient_quota') || ($status === 402)) {
            return new ProviderQuotaExceededException($message, $status, $payload);
        }

        if ($status === 401 || $status === 403 || str_contains($normalized, 'auth')) {
            return new ProviderAuthenticationException($message, $status, $payload);
        }

        if ($status === 408) {
            return new ProviderTransientException($message, $status, $payload);
        }

        if (in_array($status, [400, 404, 409, 422], true) || str_contains($normalized, 'invalid')) {
            return new ProviderInvalidRequestException($message, $status, $payload);
        }

        if (($status !== null && $status >= 500) || str_contains($normalized, 'overloaded') || str_contains($normalized, 'server')) {
            return new ProviderTransientException($message, $status, $payload);
        }

        if ($requestWasAccepted && $status === null) {
            return new ProviderTransientException($message, null, $payload);
        }

        return new ProviderInvalidRequestException($message, $status, $payload);
    }

    private static function decodeJson(string $body): ?array {
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        return self::decodeJsonFromSse($body);
    }

    private static function safeBody(HttpResponse $response): string {
        if ($response->isStreamed()) {
            return '';
        }
        return $response->body();
    }

    private static function safeBodyFromResponse(HttpResponse $response): string {
        if ($response->isStreamed()) {
            return '';
        }
        return $response->body();
    }

    /**
     * @return array{0: string|null, 1: string}
     */
    private static function extractErrorDetails(?array $payload): array {
        if (!is_array($payload)) {
            return [null, 'Provider error'];
        }

        $error = $payload['error'] ?? $payload['errors'] ?? null;

        if (is_string($error)) {
            return [null, $error];
        }

        if (is_array($error)) {
            $type = $error['type'] ?? $error['code'] ?? $payload['type'] ?? null;
            $message = $error['message'] ?? $error['detail'] ?? $payload['message'] ?? 'Provider error';
            $param = $error['param'] ?? null;
            $code = $error['code'] ?? null;
            $formatted = self::formatMessageWithDetails((string) $message, $param, $code);
            return [$type ? (string) $type : null, $formatted];
        }

        $type = $payload['type'] ?? null;
        $message = $payload['message'] ?? 'Provider error';

        $param = $payload['param'] ?? null;
        $code = $payload['code'] ?? null;
        $formatted = self::formatMessageWithDetails((string) $message, $param, $code);

        return [$type ? (string) $type : null, $formatted];
    }

    private static function decodeJsonFromSse(string $body): ?array {
        if ($body === '') {
            return null;
        }

        $lines = preg_split('/\R/', $body) ?: [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if (!str_starts_with($trimmed, 'data:')) {
                continue;
            }

            $data = trim(substr($trimmed, 5));
            if ($data === '' || $data === '[DONE]') {
                continue;
            }

            $decoded = json_decode($data, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    private static function formatMessageWithDetails(string $message, mixed $param, mixed $code): string {
        $details = [];
        if (is_string($param) && $param !== '') {
            $details[] = "param={$param}";
        }
        if (is_string($code) && $code !== '') {
            $details[] = "code={$code}";
        }
        if ($details === []) {
            return $message;
        }
        $detailsText = implode(', ', $details);
        return "{$message} ({$detailsText})";
    }
}
