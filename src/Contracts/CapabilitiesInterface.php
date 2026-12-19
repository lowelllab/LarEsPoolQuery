<?php

declare(strict_types=1);

namespace Lowell\EsQueryBuilder\Contracts;

use Lowell\EsQueryBuilder\Advanced\EsFeature;

interface CapabilitiesInterface
{
    public function supports(EsFeature|string $feature): bool;

    /** @throws \Lowell\EsQueryBuilder\Advanced\UnsupportedFeatureException */
    public function assertSupports(EsFeature|string $feature): void;
}
