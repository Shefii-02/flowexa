<?php

namespace App\Modules\WaChat\Exceptions;

use RuntimeException;

/** A WA Chat gateway call that could not be done. The message is user-facing; `status` is the HTTP status the portal answers with. */
class WaChatGatewayException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
