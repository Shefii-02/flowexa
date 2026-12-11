<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Grace period (days)
    |--------------------------------------------------------------------------
    |
    | After a company's plan_expires_at (or trial_ends_at) passes, the account
    | stays usable for this many days so a late renewal doesn't lock people
    | out mid-work. During grace the dashboard shows an "expired — renew now"
    | banner. Once the grace window also passes, the daily
    | `subscriptions:sweep` command sets the company status to "expired" and
    | EnsureCompanyActiveV2 blocks all data routes with a 402 until they renew.
    |
    */
    // inbound WhatsApp / Instagram / Meta-lead events received while a plan had ended are replayed after renewal if no older than this
    'held_events_days' => (int) env('BILLING_HELD_EVENTS_DAYS', 7),
    'grace_days' => (int) env('BILLING_GRACE_DAYS', 3),

    /*
    |--------------------------------------------------------------------------
    | Add-on expiry warning (days)
    |--------------------------------------------------------------------------
    | Plans use their own `alert_before_days`; add-ons warn this many days before they lapse.
    */
    'addon_alert_days' => (int) env('BILLING_ADDON_ALERT_DAYS', 7),
];
