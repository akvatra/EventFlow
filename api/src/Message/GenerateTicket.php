<?php

namespace App\Message;

final readonly class GenerateTicket
{
    public function __construct(public int $registrationId)
    {
    }
}
