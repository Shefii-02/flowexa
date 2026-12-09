<?php

/** Why a lead was lost — the fixed categories the Lost-reasons report groups by (the typed note stays as the detail). Keywords classify older leads that only have a note. */
return [
    'price'          => ['label' => 'Price too high',              'words' => ['price', 'expensive', 'costly', 'fee', 'fees', 'afford', 'discount', 'rate too']],
    'competitor'     => ['label' => 'Chose a competitor',          'words' => ['competitor', 'another company', 'other company', 'elsewhere', 'went with', 'joined other']],
    'budget'         => ['label' => 'No budget',                   'words' => ['budget', 'no money', 'funds']],
    'timing'         => ['label' => 'Bad timing / not now',        'words' => ['timing', 'later', 'next year', 'next month', 'not now', 'postpone', 'delay']],
    'not_interested' => ['label' => 'Not interested',              'words' => ['not interested', 'no interest', 'dont want', "don't want", 'declined', 'refused']],
    'no_response'    => ['label' => 'Could not reach / no response', 'words' => ['no response', 'not responding', 'unreachable', 'not reachable', "didn't pick", 'did not pick', 'no answer', 'switched off', 'busy']],
    'wrong_number'   => ['label' => 'Wrong / invalid number',      'words' => ['wrong number', 'invalid', 'not exist', 'fake']],
    'duplicate'      => ['label' => 'Duplicate lead',              'words' => ['duplicate', 'already a lead', 'same lead']],
    'other'          => ['label' => 'Other',                       'words' => []],
];
