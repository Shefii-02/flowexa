<?php

namespace App\Mcp\Concerns;

use App\Modules\Contact\Exceptions\ContactException;
use App\Modules\Lead\Exceptions\LeadException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Laravel\Mcp\Response;

/**
 * The lead and contact services refuse with their own exceptions (written for the portal's JSON errors). This turns them into what an
 * AI app should see: a missing or not-yours record becomes "Not found." (the same answer for both, so an id from another company or
 * another person's lead is never confirmed to exist); every other refusal (duplicate lead, reason needed, at capacity …) keeps its
 * own plain sentence. Anything else is left to TeamzoTool's generic handling.
 */
trait TranslatesModuleErrors
{
    /** @param callable():array $work */
    protected function translating(callable $work): array|Response
    {
        try {
            return $work();
        } catch (LeadException|ContactException $e) {
            if (in_array($e->getErrorCode(), ['lead_not_found', 'forbidden', 'contact_not_found'], true)) {
                throw new ModelNotFoundException();
            }

            return Response::error($e->getMessage());
        }
    }
}
