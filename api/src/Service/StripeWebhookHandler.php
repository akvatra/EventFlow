<?php

namespace App\Service;

use App\Entity\Registration;
use App\Entity\StripeEventReceipt;
use App\Repository\RegistrationRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class StripeWebhookHandler
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RegistrationRepository $registrations,
        private readonly TicketIssuer $ticketIssuer,
        #[Autowire('%env(STRIPE_WEBHOOK_SECRET)%')]
        private readonly string $webhookSecret,
    ) {
    }

    public function handle(string $payload, string $signature): void
    {
        if ('' === $this->webhookSecret) {
            throw new ServiceUnavailableHttpException(null, 'La vérification Stripe n’est pas configurée.');
        }

        try {
            $event = Webhook::constructEvent($payload, $signature, $this->webhookSecret);
        } catch (\UnexpectedValueException|SignatureVerificationException $exception) {
            throw new BadRequestHttpException('Signature Stripe invalide.', $exception);
        }

        try {
            $this->entityManager->wrapInTransaction(function () use ($event): void {
                if ($this->entityManager->find(StripeEventReceipt::class, $event->id)) {
                    return;
                }

                $this->entityManager->persist(new StripeEventReceipt($event->id, $event->type));

                if (!\in_array($event->type, ['checkout.session.completed', 'checkout.session.expired'], true)) {
                    return;
                }

                $session = $event->data->object;
                $registrationId = filter_var(
                    $session->metadata->registration_id ?? null,
                    FILTER_VALIDATE_INT,
                );
                $sessionId = $session->id ?? null;
                if (false === $registrationId || !\is_string($sessionId)) {
                    return;
                }

                $registration = $this->registrations->findOneBy([
                    'id' => $registrationId,
                    'checkoutSessionId' => $sessionId,
                ]);
                if (!$registration instanceof Registration || Registration::STATUS_PENDING !== $registration->getStatus()) {
                    return;
                }

                if ('checkout.session.completed' === $event->type && 'paid' === ($session->payment_status ?? null)) {
                    $registration->setStatus(Registration::STATUS_PAID);
                    $this->ticketIssuer->issue($registration);
                } elseif ('checkout.session.expired' === $event->type) {
                    $registration->setStatus(Registration::STATUS_EXPIRED);
                }
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent delivery already recorded this Stripe event.
        }
    }
}
