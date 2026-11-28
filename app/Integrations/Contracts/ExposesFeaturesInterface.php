<?php

namespace App\Integrations\Contracts;

use App\Domain\Features\FeatureDescriptor;

/**
 * The escape hatch of the feature catalogue (docs/architecture/device-features.md): features a template cannot say,
 * because they need logic (a sequence of calls, a state machine). Most native features need no class at all: the
 * device describes itself (introspection) or a manifest in config/features.php declares them.
 */
interface ExposesFeaturesInterface
{
    /** @return list<FeatureDescriptor> source `php`, transport `php` */
    public function features(): array;

    /** The current value of a readable feature. */
    public function readFeature(string $key): mixed;

    /**
     * @param  array<string, mixed>  $params  already validated against the descriptor
     *
     * @throws \App\Integrations\Common\UnsupportedOperationException
     */
    public function invokeFeature(string $key, array $params): mixed;
}
