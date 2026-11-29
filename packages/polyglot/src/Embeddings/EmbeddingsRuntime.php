<?php

declare(strict_types=1);

namespace Cognesy\Polyglot\Embeddings;

use Cognesy\Events\Contracts\CanHandleEvents;
use Cognesy\Http\Contracts\CanSendHttpRequests;
use Cognesy\Http\Creation\HttpClientBuilder;
use Cognesy\Http\Creation\HttpClientDefaults;
use Cognesy\Logging\EventLog;
use Cognesy\Polyglot\Embeddings\Config\EmbeddingsConfig;
use Cognesy\Polyglot\Embeddings\Contracts\CanCreateEmbeddings;
use Cognesy\Polyglot\Embeddings\Contracts\CanHandleVectorization;
use Cognesy\Polyglot\Embeddings\Contracts\CanProvideEmbeddingsDrivers;
use Cognesy\Polyglot\Embeddings\Contracts\CanResolveEmbeddingsConfig;
use Cognesy\Polyglot\Embeddings\Contracts\HasExplicitEmbeddingsDriver;
use Cognesy\Polyglot\Embeddings\Creation\EmbeddingsDriverRegistry;
use Cognesy\Polyglot\Embeddings\Data\EmbeddingsRequest;
use Cognesy\Polyglot\Embeddings\Events\EmbeddingsDriverBuilt;
use Cognesy\Polyglot\Embeddings\Models\ModelCatalog;
use Cognesy\Polyglot\Support\Redaction\SensitiveDataRedactor;
use Cognesy\Polyglot\Support\Retry\CanDelayRetries;
use InvalidArgumentException;
use Override;

final class EmbeddingsRuntime implements CanCreateEmbeddings
{
    private ?CanDelayRetries $retryDelay = null;

    public function __construct(
        private readonly CanHandleVectorization $driver,
        private readonly CanHandleEvents $events,
        private readonly ?ModelCatalog $models = null,
        private readonly string $driverName = '',
        private readonly string $defaultModel = '',
    ) {}

    #[Override]
    public function create(EmbeddingsRequest $request): PendingEmbeddings
    {
        if (! $request->hasInputs()) {
            throw new InvalidArgumentException('Input data is required');
        }
        $model = $request->model() !== '' ? $request->model() : $this->defaultModel;
        $request = $request->withModel($model);
        if ($this->models !== null && $model !== '') {
            $request = $request->withModelProfile($this->models->find($this->driverName, $model));
        }
        $maxInputs = $request->modelProfile()?->maxInputs;
        if ($maxInputs !== null && count($request->inputs()) > $maxInputs) {
            throw new InvalidArgumentException("Number of inputs exceeds the model limit of {$maxInputs}");
        }

        return new PendingEmbeddings(
            request: $request,
            driver: $this->driver,
            events: $this->events,
            retryDelay: $this->retryDelay,
        );
    }

    /** Selects how retry backoff waits; the default uses synchronous sleep. */
    public function withRetryDelay(CanDelayRetries $retryDelay): self {
        $copy = clone $this;
        $copy->retryDelay = $retryDelay;
        return $copy;
    }

    public static function fromConfig(
        EmbeddingsConfig $config,
        ?CanHandleEvents $events = null,
        ?CanSendHttpRequests $httpClient = null,
        ?CanProvideEmbeddingsDrivers $drivers = null,
        ?ModelCatalog $models = null,
    ): self {
        $events = self::resolveEvents($events);
        $httpClient = self::resolveHttpClient($events, $httpClient);
        $driver = self::makeDriver(
            config: $config,
            events: $events,
            httpClient: $httpClient,
            drivers: $drivers,
        );

        return new self(
            driver: $driver,
            events: $events,
            models: $models,
            driverName: $config->driver,
            defaultModel: $config->model,
        );
    }

    private static function fromResolver(
        CanResolveEmbeddingsConfig $resolver,
        ?CanHandleEvents $events = null,
        ?CanSendHttpRequests $httpClient = null,
        ?CanProvideEmbeddingsDrivers $drivers = null,
        ?ModelCatalog $models = null,
    ): self {
        $events = self::resolveEvents($events);
        $config = $resolver->resolveConfig();
        $driver = match (true) {
            $resolver instanceof HasExplicitEmbeddingsDriver && $resolver->explicitEmbeddingsDriver() !== null => $resolver->explicitEmbeddingsDriver(),
            default => self::makeDriver(
                config: $config,
                events: $events,
                httpClient: self::resolveHttpClient($events, $httpClient),
                drivers: $drivers,
            ),
        };

        return new self(
            driver: $driver,
            events: $events,
            models: $models,
            driverName: $config->driver,
            defaultModel: $config->model,
        );
    }

    public static function fromProvider(
        EmbeddingsProvider $provider,
        ?CanHandleEvents $events = null,
        ?CanSendHttpRequests $httpClient = null,
        ?CanProvideEmbeddingsDrivers $drivers = null,
        ?ModelCatalog $models = null,
    ): self {
        return self::fromResolver(
            resolver: $provider,
            events: $events,
            httpClient: $httpClient,
            drivers: $drivers,
            models: $models,
        );
    }

    /** @param callable(object):void $listener */
    public function onEvent(string $class, callable $listener, int $priority = 0): self
    {
        $this->events->addListener($class, $listener, $priority);

        return $this;
    }

    /** @param callable(object):void $listener */
    public function wiretap(callable $listener): self
    {
        $this->events->wiretap($listener);

        return $this;
    }

    private static function makeDriver(
        EmbeddingsConfig $config,
        CanHandleEvents $events,
        CanSendHttpRequests $httpClient,
        ?CanProvideEmbeddingsDrivers $drivers,
    ): CanHandleVectorization {
        $driverName = $config->driver;
        if (empty($driverName)) {
            throw new InvalidArgumentException('Provider type not specified in the configuration.');
        }

        $driver = self::resolveDrivers($drivers)->makeDriver($driverName, $config, $httpClient, $events);

        $events->dispatch(new EmbeddingsDriverBuilt([
            'driverClass' => get_class($driver),
            'config' => self::redactedConfig($config),
            'httpClient' => get_class($httpClient),
        ]));

        return $driver;
    }

    private static function resolveDrivers(?CanProvideEmbeddingsDrivers $drivers): CanProvideEmbeddingsDrivers
    {
        return $drivers ?? EmbeddingsDriverRegistry::default();
    }

    private static function resolveHttpClient(
        CanHandleEvents $events,
        ?CanSendHttpRequests $httpClient,
    ): CanSendHttpRequests {
        if ($httpClient !== null) {
            return $httpClient;
        }

        // Implicit-build path: consult the ambient middleware registry (default
        // empty). Explicit clients returned above never reach this hook.
        return HttpClientDefaults::applyTo(new HttpClientBuilder(events: $events))->create();
    }

    private static function resolveEvents(?CanHandleEvents $events): CanHandleEvents
    {
        if ($events !== null) {
            return $events;
        }

        return EventLog::root('polyglot.embeddings.runtime');
    }

    /**
     * @return array<string,mixed>
     */
    private static function redactedConfig(EmbeddingsConfig $config): array
    {
        return SensitiveDataRedactor::redactValues($config->toArray());
    }
}
