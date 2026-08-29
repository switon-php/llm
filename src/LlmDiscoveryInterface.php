<?php

declare(strict_types=1);

namespace Switon\Llm;

/**
 * Fills {@see LlmProvidersInterface} from YAML or DI config.
 *
 * @see \Switon\Llm\LlmDiscovery
 */
interface LlmDiscoveryInterface
{
    /**
     * Build one client per catalog route and {@see LlmProvidersInterface::add()} it.
     * A successfully loaded file replaces configured providers and aliases. A missing file
     * leaves them in place. Set `file` to null to skip file discovery.
     *
     * The first model claiming an alias wins over later aliases and top-level mappings.
     * A top-level target can be a full route or the first matching short key.
     * Unresolved targets are skipped.
     */
    public function discover(): void;
}
