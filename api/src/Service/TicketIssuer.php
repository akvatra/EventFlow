<?php

namespace App\Service;

use App\Entity\Registration;
use App\Message\GenerateTicket;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

final class TicketIssuer
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    public function issue(Registration $registration): void
    {
        if (null === $registration->getTicketToken()) {
            $registration->setTicketToken(bin2hex(random_bytes(32)));
            $this->entityManager->flush();
        }

        $registrationId = $registration->getId();
        if (null === $registrationId) {
            throw new \LogicException('A registration must be persisted before issuing its ticket.');
        }

        $this->messageBus->dispatch(new GenerateTicket($registrationId));
    }
}
