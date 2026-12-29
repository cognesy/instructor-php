<?php

declare(strict_types=1);

use Cognesy\Config\Config;
use Cognesy\Polyglot\Decision\Data\DecisionPricing;
use Cognesy\Polyglot\Decision\Data\DecisionUsage;
use Cognesy\Polyglot\Decision\Models\DecisionModel;
use Cognesy\Polyglot\Decision\Models\DecisionPrimitiveSupport;
use Cognesy\Polyglot\Decision\Models\ModelCatalog;
use Cognesy\Polyglot\Decision\Pricing\FlatRateCostCalculator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

beforeEach(function (): void {
    $this->decisionModelRoot = sys_get_temp_dir().'/decision-models-'.bin2hex(random_bytes(8));
    mkdir($this->decisionModelRoot, 0700, true);
});

afterEach(function (): void {
    (new Filesystem)->remove($this->decisionModelRoot);
    Config::flushSourceCache();
});

function writeDecisionModelRecord(
    string $root,
    string $driver,
    string $model,
    array $facts = [],
): string {
    $path = $root.'/'.ModelCatalog::relativePath($driver, $model);
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0700, true);
    }
    file_put_contents($path, Yaml::dump([
        'schemaVersion' => 1,
        'version' => 'fixture-v1',
        'profile' => ['driver' => $driver, 'model' => $model, ...$facts],
    ], 8, 2));

    return $path;
}

it('loads pinned and alias Jev facts independently', function (): void {
    $catalog = ModelCatalog::discover();
    $pinned = $catalog->find('typesafe', 'jev-1.13.0');
    $alias = $catalog->find('typesafe', 'jev-latest');

    expect($pinned->maxRequestTokens)->toBe(64000)
        ->and($pinned->maxStateAndQuestionTokens)->toBe(32000)
        ->and($pinned->pricing?->inputPerMToken)->toBe(0.042)
        ->and($pinned->pricing?->outputPerMToken)->toBe(0.0)
        ->and($pinned->capabilities->choice)->toBe(DecisionPrimitiveSupport::Native)
        ->and($pinned->capabilities->noul)->toBe(DecisionPrimitiveSupport::Native)
        ->and($pinned->capabilities->score)->toBe(DecisionPrimitiveSupport::Native)
        ->and($alias->model)->toBe('jev-latest')
        ->and($alias)->not->toBe($pinned);
});

it('loads Jeff primitive facts under the returned model identity', function (): void {
    $model = ModelCatalog::discover()->find('jeff', 'gliformer-large-v1');

    expect($model->model)->toBe('gliformer-large-v1')
        ->and($model->capabilities->choice)->toBe(DecisionPrimitiveSupport::Native)
        ->and($model->capabilities->noul)->toBe(DecisionPrimitiveSupport::Native)
        ->and($model->capabilities->score)->toBe(DecisionPrimitiveSupport::Native);
});

it('loads classifier.dev projected primitive facts', function (): void {
    $model = ModelCatalog::discover()->find('classifier-dev', 'fast');

    expect($model->model)->toBe('fast')
        ->and($model->capabilities->choice)->toBe(DecisionPrimitiveSupport::Native)
        ->and($model->capabilities->noul)->toBe(DecisionPrimitiveSupport::Projected)
        ->and($model->capabilities->score)->toBe(DecisionPrimitiveSupport::Projected);
});

it('loads every Laya route with native primitive facts and explicit context limits', function (): void {
    $catalog = ModelCatalog::discover();

    foreach (['laya' => 512, 'laya-multilingual' => 1024, 'laya-typed-decisions' => 1024] as $route => $limit) {
        $model = $catalog->find('laya', $route);
        expect($model->maxStateAndQuestionTokens)->toBe($limit)
            ->and($model->capabilities->choice)->toBe(DecisionPrimitiveSupport::Native)
            ->and($model->capabilities->noul)->toBe(DecisionPrimitiveSupport::Native)
            ->and($model->capabilities->score)->toBe(DecisionPrimitiveSupport::Native);
    }
});

it('loads RESPAN Noul-only capabilities and free and pro pricing', function (): void {
    $catalog = ModelCatalog::discover();
    $free = $catalog->find('respan', 'span-01-free');
    $pro = $catalog->find('respan', 'span-01-pro');

    expect($free->capabilities->choice)->toBe(DecisionPrimitiveSupport::Unsupported)
        ->and($free->capabilities->noul)->toBe(DecisionPrimitiveSupport::Native)
        ->and($free->capabilities->score)->toBe(DecisionPrimitiveSupport::Unsupported)
        ->and($free->pricing?->inputPerMToken)->toBe(0.0)
        ->and($free->pricing?->outputPerMToken)->toBe(0.0)
        ->and($free->maxRequestTokens)->toBeNull()
        ->and($pro->pricing?->inputPerMToken)->toBe(0.02)
        ->and($pro->pricing?->outputPerMToken)->toBe(0.0);
});

it('loads Clef routes with native primitives, context window, and input pricing', function (): void {
    $catalog = ModelCatalog::discover();

    foreach (['clef' => 0.24, 'clef-flash' => 0.09] as $route => $price) {
        $model = $catalog->find('clef', $route);
        expect($model->maxRequestTokens)->toBe(65536)
            ->and($model->capabilities->choice)->toBe(DecisionPrimitiveSupport::Native)
            ->and($model->capabilities->noul)->toBe(DecisionPrimitiveSupport::Native)
            ->and($model->capabilities->score)->toBe(DecisionPrimitiveSupport::Native)
            ->and($model->pricing?->inputPerMToken)->toBe($price)
            ->and($model->pricing?->outputPerMToken)->toBe(0.0);
    }
});

it('loads the Perplexity decider with native primitives, input limit, and input pricing', function (): void {
    $model = ModelCatalog::discover()->find('perplexity', 'pplx-decider-v1-27b');

    expect($model->maxRequestTokens)->toBe(262143)
        ->and($model->capabilities->choice)->toBe(DecisionPrimitiveSupport::Native)
        ->and($model->capabilities->noul)->toBe(DecisionPrimitiveSupport::Native)
        ->and($model->capabilities->score)->toBe(DecisionPrimitiveSupport::Native)
        ->and($model->pricing?->inputPerMToken)->toBe(0.04)
        ->and($model->pricing?->outputPerMToken)->toBe(0.0);
});

it('loads the Fastino GLiDE record from its encoded path with per-question limit and input pricing', function (): void {
    $model = ModelCatalog::discover()->find('fastino', 'fastino/GLiDE');
    $cost = (new FlatRateCostCalculator)->calculate(new DecisionUsage(inputTokens: 2_000_000, outputTokens: 500), $model->pricing);

    expect(ModelCatalog::relativePath('fastino', 'fastino/GLiDE'))->toBe('fastino/fastino%2FGLiDE.yaml')
        ->and($model->model)->toBe('fastino/GLiDE')
        ->and($model->maxRequestTokens)->toBeNull()
        ->and($model->maxStateAndQuestionTokens)->toBe(40000)
        ->and($model->capabilities->choice)->toBe(DecisionPrimitiveSupport::Native)
        ->and($model->capabilities->noul)->toBe(DecisionPrimitiveSupport::Native)
        ->and($model->capabilities->score)->toBe(DecisionPrimitiveSupport::Native)
        ->and($model->pricing?->inputPerMToken)->toBe(0.15)
        ->and($model->pricing?->outputPerMToken)->toBe(0.0)
        ->and($cost?->total)->toEqualWithDelta(0.30, 0.0000001);
});

it('loads every Basal model with native primitives and no deployment-dependent facts', function (): void {
    $catalog = ModelCatalog::discover();
    $names = [
        'basal-3.0-mini', 'basal-3.0-max',
        'basal-omni-2.0-nano', 'basal-omni-2.0-mini', 'basal-omni-2.0-max',
        'basal-cortex-1.0-max', 'basal-cortex-1.0-max-compact', 'basal-cortex-1.0-edge',
        'basal-cortex-1.0-expert', 'basal-cortex-1.0-expert-compact', 'basal-cortex-1.0-expert-edge',
        'basal-cortex-1.0-ultra', 'basal-cortex-1.0-ultra-compact', 'basal-cortex-1.0-ultra-edge',
    ];

    foreach ($names as $name) {
        $model = $catalog->find('basal', $name);
        expect($model->model)->toBe($name)
            ->and($model->capabilities->choice)->toBe(DecisionPrimitiveSupport::Native)
            ->and($model->capabilities->noul)->toBe(DecisionPrimitiveSupport::Native)
            ->and($model->capabilities->score)->toBe(DecisionPrimitiveSupport::Native)
            ->and($model->maxRequestTokens)->toBeNull()
            ->and($model->pricing)->toBeNull();
    }
});

it('returns typed unknown facts for uncatalogued decision models', function (): void {
    $model = ModelCatalog::fromPaths($this->decisionModelRoot)->find('typesafe', 'jev-next');

    expect($model->driver)->toBe('typesafe')
        ->and($model->model)->toBe('jev-next')
        ->and($model->maxRequestTokens)->toBeNull()
        ->and($model->capabilities->choice)->toBe(DecisionPrimitiveSupport::Unknown)
        ->and($model->capabilities->toArray())->toBe([])
        ->and($model->pricing)->toBeNull();
});

it('round-trips native projected unsupported and unknown primitive capabilities', function (): void {
    $model = DecisionModel::fromArray([
        'driver' => 'classifier-dev',
        'model' => 'fast',
        'capabilities' => [
            'choice' => 'native',
            'noul' => 'projected',
            'score' => 'unsupported',
        ],
    ]);

    expect($model->capabilities->choice)->toBe(DecisionPrimitiveSupport::Native)
        ->and($model->capabilities->noul)->toBe(DecisionPrimitiveSupport::Projected)
        ->and($model->capabilities->score)->toBe(DecisionPrimitiveSupport::Unsupported)
        ->and(DecisionModel::fromArray($model->toArray())->toArray())->toEqual($model->toArray());
});

it('loads only the exact selected record and uses whole-record precedence', function (): void {
    $project = $this->decisionModelRoot.'/project';
    $package = $this->decisionModelRoot.'/package';
    file_put_contents($this->decisionModelRoot.'/unrelated.yaml', 'invalid: [');
    writeDecisionModelRecord($package, 'typesafe', 'same', [
        'maxRequestTokens' => 64000,
        'maxStateAndQuestionTokens' => 32000,
    ]);
    writeDecisionModelRecord($project, 'typesafe', 'same', ['maxRequestTokens' => 12000]);

    $model = ModelCatalog::fromPaths($project, $package)->find('typesafe', 'same');

    expect($model->maxRequestTokens)->toBe(12000)
        ->and($model->maxStateAndQuestionTokens)->toBeNull();
});

it('rejects malformed selected records and model facts', function (array $facts): void {
    expect(fn () => DecisionModel::fromArray([
        'driver' => 'typesafe',
        'model' => 'jev-test',
        ...$facts,
    ]))->toThrow(InvalidArgumentException::class);
})->with([
    'unknown field' => [['contextWindow' => 64000]],
    'zero limit' => [['maxRequestTokens' => 0]],
    'string limit' => [['maxStateAndQuestionTokens' => '32000']],
    'empty pricing' => [['pricing' => []]],
    'partial pricing' => [['pricing' => ['inputPerMToken' => 0.042]]],
    'negative pricing' => [['pricing' => ['inputPerMToken' => -1, 'outputPerMToken' => 0]]],
    'infinite pricing' => [['pricing' => ['inputPerMToken' => INF, 'outputPerMToken' => 0]]],
    'capabilities list' => [['capabilities' => ['native']]],
    'unknown capability' => [['capabilities' => ['choice' => 'maybe']]],
]);

it('estimates cost only when required usage is known', function (): void {
    $calculator = new FlatRateCostCalculator;
    $jev = new DecisionPricing(inputPerMToken: 0.042, outputPerMToken: 0);
    $paidOutput = new DecisionPricing(inputPerMToken: 0, outputPerMToken: 2);
    $free = new DecisionPricing(inputPerMToken: 0, outputPerMToken: 0);

    $cost = $calculator->calculate(new DecisionUsage(1_000_000, null), $jev);

    expect($cost?->total)->toBe(0.042)
        ->and($cost?->breakdown)->toBe(['input' => 0.042, 'output' => 0.0])
        ->and($calculator->calculate(new DecisionUsage(null, 100), $jev))->toBeNull()
        ->and($calculator->calculate(new DecisionUsage(null, null), $paidOutput))->toBeNull()
        ->and($calculator->calculate(new DecisionUsage(null, null), $free)?->total)->toBe(0.0);
});

it('rejects record identity mismatch and unsupported schema', function (): void {
    $path = writeDecisionModelRecord($this->decisionModelRoot, 'typesafe', 'first');
    rename($path, $this->decisionModelRoot.'/typesafe/second.yaml');

    expect(fn () => ModelCatalog::fromPaths($this->decisionModelRoot)->find('typesafe', 'second'))
        ->toThrow(InvalidArgumentException::class, 'identity');

    file_put_contents(
        $this->decisionModelRoot.'/typesafe/second.yaml',
        "schemaVersion: 2\nversion: fixture-v1\nprofile: {}\n",
    );
    Config::flushSourceCache();

    expect(fn () => ModelCatalog::fromPaths($this->decisionModelRoot)->find('typesafe', 'second'))
        ->toThrow(InvalidArgumentException::class, 'schemaVersion');
});
