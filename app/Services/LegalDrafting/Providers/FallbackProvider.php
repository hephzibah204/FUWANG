<?php

namespace App\Services\LegalDrafting\Providers;

use App\Services\LegalDrafting\LegalDraftRequest;

/**
 * Placeholder used when no real drafting service is configured.
 * It must never produce a document a customer can be charged for
 * (P1-28), so it reports it cannot draft and throws if called.
 */
class FallbackProvider implements DraftingProvider
{
    public function canDraft(): bool
    {
        return false;
    }

    public function name(): string
    {
        return 'fallback';
    }

    public function draftHtml(LegalDraftRequest $req): string
    {
        throw new \RuntimeException('Legal drafting is not available right now.');
    }
}
