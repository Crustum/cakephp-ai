<?php
declare(strict_types=1);

namespace Crustum\Ai\Contracts;

use Crustum\Ai\Contracts\Providers\TextProvider;
use Crustum\Ai\Gateway\RunContext;

/**
 * Run Provider Enricher Interface
 *
 * Allows a provider to enrich itself for one generation run — for example
 * with per-run HTTP headers derived from the run context — before the
 * generation loop sends its first step. The loop applies the enrichment
 * once per run and keeps using the returned provider instance for every
 * step; the configured provider itself is not modified unless the
 * implementation chooses to mutate it.
 */
interface RunProviderEnricher
{
    /**
     * Get the provider instance enriched for the given run.
     *
     * @param \Crustum\Ai\Contracts\Providers\TextProvider $provider Provider for this run
     * @param \Crustum\Ai\Gateway\RunContext|null $context Run context, or null outside an agent run
     * @return \Crustum\Ai\Contracts\Providers\TextProvider
     */
    public function enrichProviderForRun(TextProvider $provider, ?RunContext $context): TextProvider;
}
