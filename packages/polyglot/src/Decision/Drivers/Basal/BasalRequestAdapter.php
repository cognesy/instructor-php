<?php

declare(strict_types=1);

namespace Cognesy\Polyglot\Decision\Drivers\Basal;

use Cognesy\Http\Data\HttpRequest;
use Cognesy\Http\Telemetry\HttpRequestTelemetry;
use Cognesy\Polyglot\Decision\Config\DecisionConfig;
use Cognesy\Polyglot\Decision\Contracts\DecisionRequestAdapter;
use Cognesy\Polyglot\Decision\Data\DecisionRequest;
use Cognesy\Polyglot\Decision\Drivers\SystemOne\SystemOneRequestEncoder;
use Cognesy\Polyglot\Decision\Exceptions\DecisionInvalidRequestException;
use Cognesy\Polyglot\Decision\Questions\Choice;
use Cognesy\Polyglot\Decision\Questions\Noul;
use Cognesy\Polyglot\Decision\Questions\Score;
use Override;

final readonly class BasalRequestAdapter implements DecisionRequestAdapter
{
    public const int MAX_SCORE_LEVELS = 255;

    private SystemOneRequestEncoder $encoder;

    public function __construct(
        private DecisionConfig $config,
        ?SystemOneRequestEncoder $encoder = null,
    ) {
        $this->encoder = $encoder ?? new SystemOneRequestEncoder('Basal', self::MAX_SCORE_LEVELS);
    }

    #[Override]
    public function toHttpClientRequest(DecisionRequest $request): HttpRequest
    {
        $model = $request->model() ?? $this->config->model;
        $this->config->assertRoutingIdentity($model);
        $this->config->assertHttpTarget();
        foreach ($request->questions()->all() as $question) {
            $this->assertTextLevels($question);
        }

        $httpRequest = new HttpRequest(
            url: rtrim($this->config->apiUrl, '/').'/'.ltrim($this->config->endpoint, '/'),
            method: 'POST',
            headers: [
                ...match (trim($this->config->apiKey)) {
                    '' => [],
                    default => ['Authorization' => "Bearer {$this->config->apiKey}"],
                },
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            body: $this->encoder->encode($request, $model),
            options: [],
        );

        $correlation = $request->telemetryCorrelation();

        return match ($correlation) {
            null => $httpRequest,
            default => HttpRequestTelemetry::withCorrelation($httpRequest, $correlation),
        };
    }

    /** Basal returns every legend entry as text, so a structured level could not be matched to its question. */
    private function assertTextLevels(Noul|Choice|Score $question): void
    {
        if (! $question instanceof Score) {
            return;
        }
        foreach ($question->levels()->toArray() as $level) {
            if (! is_string($level)) {
                throw new DecisionInvalidRequestException(
                    "Basal Score levels must be text for question '{$question->id()}'.",
                );
            }
        }
    }
}
