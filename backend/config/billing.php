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

    /*
    |--------------------------------------------------------------------------
    | Invoice issuer ("our company") and tax
    |--------------------------------------------------------------------------
    | Printed at the top of every invoice PDF. Set these in .env. gst_percent is how much GST is already inside the
    | amount customers paid (0 = no tax lines on the invoice).
    */
    'seller' => [
        'name'    => env('INVOICE_SELLER_NAME', 'Univexa Technologies'),
        'address' => env('INVOICE_SELLER_ADDRESS', ''),
        'gstin'   => env('INVOICE_SELLER_GSTIN', ''),
        'pan'     => env('INVOICE_SELLER_PAN', ''),
        'email'   => env('INVOICE_SELLER_EMAIL', ''),
        'phone'   => env('INVOICE_SELLER_PHONE', ''),
        'website' => env('INVOICE_SELLER_WEBSITE', ''),
        'state'   => env('INVOICE_SELLER_STATE', ''),
    ],
    'gst_percent' => (float) env('INVOICE_GST_PERCENT', 0),
];
