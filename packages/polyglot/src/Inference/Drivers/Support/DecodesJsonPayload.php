<?php declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Drivers\Support;

use Cognesy\Polyglot\Inference\Errors\ProviderErrorClassifier;
use JsonException;
use RuntimeException;

/**
 * Shared JSON payload decoding for response adapters.
 *
 * Four adapters (Anthropic, OpenAI, OpenResponses, Gemini) carried
 * byte-identical copies of this method. They do not share a supertype --
 * OpenAIResponseAdapter is a base for many drivers, while the other three
 * implement CanTranslateInferenceResponse directly -- so this is a trait
 * rather than a base class, to avoid inventing an inheritance edge that
 * does not otherwise exist.
 */
trait DecodesJsonPayload
{
    /**
     * @return array<string,mixed>
     */
    protected function decodeJsonData(string $payload, string $context): array {
        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException($context . ' is not valid JSON.', previous: $e);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException($context . ' must decode to an object or array.');
        }

        return $decoded;
    }

    /**
     * Decodes one stream event, raising the failure if that is what the event reports. Stream
     * paths must decode through here: after a 200 status, an error event is the only sign that
     * the answer was cut short.
     *
     * @return array<string,mixed>
     */
    protected function decodeStreamEvent(string $eventBody, string $context): array {
        $data = $this->decodeJsonData($eventBody, $context);
        $error = $this->streamErrorPayload($data);
        if ($error !== null) {
            throw ProviderErrorClassifier::fromStreamPayload($error);
        }

        return $data;
    }

    /**
     * The part of a stream event that describes a failure, or null for an ordinary event.
     * Adapters override this when their provider nests the error elsewhere.
     *
     * @param array<string,mixed> $data
     * @return array<array-key,mixed>|null
     */
    protected function streamErrorPayload(array $data): ?array {
        return match (true) {
            ProviderErrorClassifier::isErrorPayload($data) => $data,
            default => null,
        };
    }
}
