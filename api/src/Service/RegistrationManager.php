<?php

namespace App\Service;

use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\User;
use App\Repository\RegistrationRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Messenger\Exception\TransportException;

final class RegistrationManager
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RegistrationRepository $registrations,
        private readonly TicketIssuer $ticketIssuer,
    ) {
    }

    public function register(int $eventId, User $user): Registration
    {
        try {
            return $this->entityManager->wrapInTransaction(function () use ($eventId, $user): Registration {
                $event = $this->entityManager->find(Event::class, $eventId, LockMode::PESSIMISTIC_WRITE);
                if (!$event instanceof Event) {
                    throw new NotFoundHttpException('Événement introuvable.');
                }

                $startsAt = $event->getStartsAt();
                if (null === $startsAt || $startsAt <= new \DateTimeImmutable()) {
                    throw new ConflictHttpException('Cet événement a déjà commencé.');
                }

                $existing = $this->registrations->findOneBy(['user' => $user, 'event' => $event]);
                if ($existing instanceof Registration) {
                    if (Registration::STATUS_CANCELLED !== $existing->getStatus() && Registration::STATUS_EXPIRED !== $existing->getStatus()) {
                        throw new ConflictHttpException('Vous êtes déjà inscrit à cet événement.');
                    }

                    if ($this->registrations->countActiveForEvent($event) >= $event->getCapacity()) {
                        throw new ConflictHttpException('Cet événement est complet.');
                    }

                    $existing
                        ->setStatus(0 === $event->getPrice() ? Registration::STATUS_CONFIRMED : Registration::STATUS_PENDING)
                        ->setCreatedAt(new \DateTimeImmutable())
                        ->setCheckoutSessionId(null)
                        ->setTicketToken(null);
                    $event->addRegistration($existing);

                    if (Registration::STATUS_CONFIRMED === $existing->getStatus()) {
                        $this->ticketIssuer->issue($existing);
                    }

                    return $existing;
                }

                if ($this->registrations->countActiveForEvent($event) >= $event->getCapacity()) {
                    throw new ConflictHttpException('Cet événement est complet.');
                }

                $registration = new Registration($user, $event);
                if ($event->getPrice() > 0) {
                    $registration->setStatus(Registration::STATUS_PENDING);
                }
                $event->addRegistration($registration);
                $this->entityManager->persist($registration);
                $this->entityManager->flush();

                if (Registration::STATUS_CONFIRMED === $registration->getStatus()) {
                    $this->ticketIssuer->issue($registration);
                }

                return $registration;
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw new ConflictHttpException('Vous êtes déjà inscrit à cet événement.', $exception);
        } catch (TransportException $exception) {
            throw new ServiceUnavailableHttpException(null, 'La file de billets est indisponible. Réessayez votre inscription.', $exception);
        }
    }

    public function cancel(int $registrationId, User $user): void
    {
        $this->entityManager->wrapInTransaction(function () use ($registrationId, $user): void {
            $registration = $this->entityManager->find(Registration::class, $registrationId);
            if (!$registration instanceof Registration || $registration->getUser()->getId() !== $user->getId()) {
                throw new NotFoundHttpException('Inscription introuvable.');
            }

            $this->entityManager->find(Event::class, $registration->getEvent()->getId(), LockMode::PESSIMISTIC_WRITE);
            $registration = $this->entityManager->find(Registration::class, $registrationId, LockMode::PESSIMISTIC_WRITE);
            if (!$registration instanceof Registration || $registration->getUser()->getId() !== $user->getId()) {
                throw new NotFoundHttpException('Inscription introuvable.');
            }

            if (Registration::STATUS_CANCELLED === $registration->getStatus() || Registration::STATUS_EXPIRED === $registration->getStatus()) {
                return;
            }

            if (Registration::STATUS_PAID === $registration->getStatus()) {
                throw new ConflictHttpException('Une inscription payée ne peut pas être annulée ici.');
            }

            $registration->setStatus(Registration::STATUS_CANCELLED);
        });
    }

    public function attachCheckoutSession(int $registrationId, string $checkoutSessionId): void
    {
        $registration = $this->entityManager->find(Registration::class, $registrationId);
        if (!$registration instanceof Registration || Registration::STATUS_PENDING !== $registration->getStatus()) {
            throw new ConflictHttpException('La réservation n’est plus en attente de paiement.');
        }

        $registration->setCheckoutSessionId($checkoutSessionId);
        $this->entityManager->flush();
    }
}
