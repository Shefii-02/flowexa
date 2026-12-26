<?php

namespace App\Modules\Lead\Services;

use Illuminate\Validation\ValidationException;

/** How an admission's credit is shared between the roles: the percentages (always 100 in total) and how the follow-up pool is split among several follow-up staff. */
class ContributionShares
{
    public const DEFAULTS = ['owner' => 60.0, 'follow_up' => 20.0, 'closer' => 20.0, 'receiver' => 0.0];
    public const RULES = ['by_followups_done', 'by_days_held', 'equal'];

    /** Fill gaps with defaults; an unknown rule becomes the default. @return array{shares: array<string,float>, follow_up_rule: string} */
    public static function normalize(array $in): array
    {
        $shares = [];
        foreach (self::DEFAULTS as $k => $d) { $shares[$k] = round((float) ($in['shares'][$k] ?? $d), 3); }
        $rule = in_array($in['follow_up_rule'] ?? null, self::RULES, true) ? $in['follow_up_rule'] : self::RULES[0];
        return ['shares' => $shares, 'follow_up_rule' => $rule];
    }

    /** Same, but refuses anything that does not add up to 100 or is unknown. @throws ValidationException */
    public static function validate(array $in): array
    {
        if (isset($in['follow_up_rule']) && !in_array($in['follow_up_rule'], self::RULES, true)) {
            throw ValidationException::withMessages(['follow_up_rule' => 'Choose how the follow-up share is split.']);
        }
        $n = self::normalize($in);
        if (min($n['shares']) < 0) { throw ValidationException::withMessages(['shares' => 'A share cannot be negative.']); }
        if (abs(array_sum($n['shares']) - 100) > 0.0005) { throw ValidationException::withMessages(['shares' => 'The shares must add up to exactly 100% (now ' . rtrim(rtrim(number_format(array_sum($n['shares']), 3, '.', ''), '0'), '.') . '%).']); }
        return $n;
    }
}
