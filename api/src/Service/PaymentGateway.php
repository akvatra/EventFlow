<?php

namespace App\Service;

use App\Entity\Registration;

interface PaymentGateway
{
    /** @return array{id: string, url: string} */
    public function createCheckoutSession(Registration $registration): array;
}
