<?php

declare(strict_types=1);

namespace Switon\Llm;

use Switon\Ai\LlmInterface;
use Switon\Core\Attribute\AiEntry;

/**
 * Select a model client for streaming chat via {@see LlmInterface::stream()}.
 *
 * Each model ID and its aliases share one catalog client. `get()` returns a clone.
 * An empty name selects the first model.
 *
 * Road-signs:
 * - model discovery at boot: LlmDiscoveryInterface
 * - route metadata and context window: Model
 * - protocol adapters: OpenAi, Anthropic
 * - catalog inspection and import: LlmCommand, CatalogMerge
 *
 * @see \Switon\Ai\Model
 * @see \Switon\Llm\Command\LlmCommand
 * @see \Switon\Llm\Import\CatalogMerge
 * @see \Switon\Llm\LlmProviders
 * @see \Switon\Llm\LlmDiscoveryInterface
 */
#[AiEntry('llm-provider', 'model-catalog', 'model-routing', 'model-alias')]
interface LlmProvidersInterface
{
    /**
     * Register `$llm` under {@see \Switon\Ai\Model::$id}. Later `add()` of the same id replaces the client.
     * Only the supplied names are updated. Previously registered aliases keep their
     * original client unless explicitly registered again.
     *
     * @param list<string> $alias
     */
    public function add(LlmInterface $llm, array $alias = []): void;

    /**
     * Clone of the catalog client for `$model` (empty = first catalog entry).
     * Use this for requests. {@see self::all()} exposes the shared catalog objects.
     *
     * @throws \Switon\Llm\Exception\ConfigurationException Unknown name or empty catalog.
     */
    public function get(string $model): LlmInterface;

    /** An empty name asks whether a default client exists. Other names match a route or alias exactly. */
    public function has(string $model): bool;

    /**
     * Catalog templates keyed by route and alias. Multiple keys can refer to one object.
     *
     * @return array<string, LlmInterface>
     */
    public function all(): array;
}
