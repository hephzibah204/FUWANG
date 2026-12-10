<?php

namespace App\Services\LegalDrafting;

use App\Services\LegalDrafting\Providers\DraftingProvider;
use App\Services\LegalDrafting\Providers\FallbackProvider;
use App\Services\LegalDrafting\Providers\GeminiFlashProvider;
use App\Services\LegalDrafting\Providers\OpenAiChatProvider;
use Illuminate\Support\Facades\Log;

class LegalDraftingService
{
    /** @var DraftingProvider[] */
    private array $providers;

    public function __construct(?array $providers = null)
    {
        $this->providers = $providers ?: [
            new GeminiFlashProvider(),
            new OpenAiChatProvider(),
            new FallbackProvider(),
        ];
    }

    /**
     * True only when a real drafting service is configured. The
     * placeholder fallback never counts (P1-28).
     */
    public function isAvailable(): bool
    {
        foreach ($this->providers as $p) {
            if ($p instanceof FallbackProvider) {
                continue;
            }
            if ($p->canDraft()) {
                return true;
            }
        }
        return false;
    }

    public function draftHtml(LegalDraftRequest $req): array
    {
        foreach ($this->providers as $p) {
            if ($p instanceof FallbackProvider || !$p->canDraft()) {
                continue;
            }
            try {
                $html = $p->draftHtml($req);
                if (!is_string($html) || trim($html) === '' || str_contains($html, 'AI drafting is not configured')) {
                    Log::warning('Legal drafting returned an empty or placeholder document', [
                        'provider' => $p->name(),
                    ]);
                    continue;
                }
                return [
                    'ok' => true,
                    'provider' => $p->name(),
                    'html' => $html,
                ];
            } catch (\Throwable $e) {
                Log::warning('Legal drafting failed', [
                    'provider' => $p->name(),
                    'error' => $e->getMessage(),
                ]);
                continue;
            }
        }

        return [
            'ok' => false,
            'provider' => null,
            'html' => null,
            'message' => 'Legal drafting is not available right now. You have not been charged. Please try again later.',
        ];
    }
}
