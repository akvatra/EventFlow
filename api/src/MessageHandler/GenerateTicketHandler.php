<?php

namespace App\MessageHandler;

use App\Entity\Registration;
use App\Message\GenerateTicket;
use App\Repository\RegistrationRepository;
use App\Service\TicketPdfGenerator;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;

#[AsMessageHandler]
final class GenerateTicketHandler
{
    public function __construct(
        private readonly RegistrationRepository $registrations,
        private readonly TicketPdfGenerator $pdfGenerator,
        private readonly MailerInterface $mailer,
    ) {
    }

    public function __invoke(GenerateTicket $message): void
    {
        $registration = $this->registrations->find($message->registrationId);
        if (!$registration instanceof Registration) {
            throw new \RuntimeException('The registration for this ticket no longer exists.');
        }

        if (!\in_array($registration->getStatus(), [Registration::STATUS_CONFIRMED, Registration::STATUS_PAID], true)) {
            return;
        }

        $pdf = $this->pdfGenerator->generate($registration);
        $this->mailer->send((new Email())
            ->from('noreply@eventflow.test')
            ->to($registration->getUser()->getEmail())
            ->subject('Votre billet pour '.$registration->getEvent()->getTitle())
            ->text('Retrouvez votre billet en pièce jointe. Présentez son QR code à l’entrée de l’événement.')
            ->attach($pdf, 'billet-eventflow.pdf', 'application/pdf'));
    }
}
