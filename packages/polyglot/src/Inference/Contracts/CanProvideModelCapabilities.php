<?php declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Contracts;

use Cognesy\Polyglot\Inference\Models\ModelCapabilities;

/** Says what a model can do on the route that this object sends its requests to. */
interface CanProvideModelCapabilities
{
    /** An empty name means the default model. Facts that no model record states are `Unknown`. */
    public function modelCapabilities(string $model): ModelCapabilities;
}
