<?php

declare(strict_types=1);

namespace Switon\Llm;

/**
 * Check whether a provider error is a context-window overflow.
 *
 * Bind another implementation to replace the phrases in {@see ContextOverflowChecker}.
 */
interface ContextOverflowCheckerInterface
{
    /**
     * The default checker accepts `context_length_exceeded` directly. Otherwise it excludes
     * rate-limit messages before matching built-in and configured overflow phrases.
     */
    public function matches(?string $code, string $message): bool;
}
