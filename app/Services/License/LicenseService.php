<?php

namespace App\Services\License;

use App\Models\LicenseActivation;
use App\Services\License\Data\LicenseSnapshot;

/**
 * Entry point used by the rest of the application. Business modules depend on
 * this class only and never on providers or the API client.
 */
class LicenseService
{
    public function __construct(
        protected LicenseValidationService $validation,
        protected LicenseFeatureService $features,
    ) {}

    public function snapshot(): LicenseSnapshot
    {
        return $this->validation->snapshot();
    }

    public function activation(): ?LicenseActivation
    {
        return $this->snapshot()->activation ?? $this->validation->activation();
    }

    public function allowsWrites(): bool
    {
        return $this->snapshot()->allowsWrites() && $this->writeBlock() === null;
    }

    /**
     * An add-on reason writes are blocked on top of the license restricted mode
     * (e.g. an enterprise child not yet connected to its parent), or null. Does
     * not consider the license itself — use allowsWrites() for the combined gate.
     *
     * @return array{message: string, route?: string}|null
     */
    public function writeBlock(): ?array
    {
        if (! app()->bound(\App\Plugins\PluginRegistry::class)) {
            return null;
        }

        return app(\App\Plugins\PluginRegistry::class)->writeBlock();
    }

    public function canUse(string $feature): bool
    {
        return $this->features->canUse($feature);
    }
}
