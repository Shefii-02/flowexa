<?php

/** Switches for finished features that are kept hidden for now. Flip the env value to turn one back on. */
return [
    // Invite staff by email so they set their own password (Add staff form + staff CSV import). Hidden for now.
    'staff_invite' => (bool) env('FEATURE_STAFF_INVITE', false),
];
