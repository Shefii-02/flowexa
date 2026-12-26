<?php

namespace App\Modules\Lead\Exceptions;

/** A handover that can't be done: the message is safe to show to the person who tried. */
class LeadHandoverException extends \DomainException {}
