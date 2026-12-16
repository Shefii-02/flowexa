<?php

namespace App\Modules\MetaAds\Exceptions;

use RuntimeException;

/**
 * A Meta Ads failure whose message is written for the user (missing targeting, AI provider not configured, Meta's own refusal text).
 * The MCP tools pass the message through instead of the generic "unexpected error".
 */
class MetaAdsException extends RuntimeException
{
}
