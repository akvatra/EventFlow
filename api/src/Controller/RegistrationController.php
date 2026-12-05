<?php

namespace App\Controller;

use App\Entity\Registration;
use App\Entity\User;
use App\Repository\RegistrationRepository;
use App\Service\PaymentGateway;
use App\Service\RegistrationManager;
use App\Service\TicketPdfGenerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api')]
final class RegistrationController extends AbstractController
{
    #[Route('/tickets/scan', name: 'ticket_scan', methods: ['POST'])]
    #[IsGranted('ROLE_SCANNER')]
    public function scanTicket(Request $request, RegistrationRepository $registrations): JsonResponse
    {
        $token = $request->toArray()['token'] ?? null;
        if (!\is_string($token) || 1 !== preg_match('/\A[a-f0-9]{64}\z/', $token)) {
            return $this->json(['status' => 'unknown', 'scannedAt' => null]);
        }

        $scannedAt = new \DateTimeImmutable();
        if (1 === $registrations->markTicketScanned($token, $scannedAt)) {
            return $this->json(['status' => 'valid', 'scannedAt' => $scannedAt->format(DATE_ATOM)]);
        }

        $registration = $registrations->findFreshByTicketToken($token);
        if (!$registration instanceof Registration
            || !\in_array($registration->getStatus(), [Registration::STATUS_CONFIRMED, Registration::STATUS_PAID], true)) {
            return $this->json(['status' => 'unknown', 'scannedAt' => null]);
        }

        $firstScannedAt = $registration->getScannedAt();

        return null === $firstScannedAt
            ? $this->json(['status' => 'unknown', 'scannedAt' => null])
            : $this->json(['status' => 'already_used', 'scannedAt' => $firstScannedAt->format(DATE_ATOM)]);
    }

    #[Route('/events/{id}/registrations', name: 'event_register', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function register(
        int $id,
        #[CurrentUser] ?User $user,
        RegistrationManager $manager,
        PaymentGateway $checkout,
    ): JsonResponse {
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $registration = $manager->register($id, $user);
        $checkoutUrl = null;
        if (Registration::STATUS_PENDING === $registration->getStatus()) {
            try {
                $session = $checkout->createCheckoutSession($registration);
                $manager->attachCheckoutSession($registration->getId(), $session['id']);
                $checkoutUrl = $session['url'];
            } catch (ServiceUnavailableHttpException $exception) {
                $manager->cancel($registration->getId(), $user);
                throw $exception;
            }
        }

        return $this->json($this->format($registration) + ['checkoutUrl' => $checkoutUrl], Response::HTTP_CREATED);
    }

    #[Route('/me/registrations', name: 'my_registrations', methods: ['GET'])]
    public function list(#[CurrentUser] ?User $user, RegistrationRepository $registrations): JsonResponse
    {
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $this->json(array_map(
            fn (Registration $registration): array => $this->format($registration),
            $registrations->findActiveForUser($user),
        ));
    }

    #[Route('/registrations/{id}', name: 'registration_cancel', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function cancel(int $id, #[CurrentUser] ?User $user, RegistrationManager $manager): Response
    {
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $manager->cancel($id, $user);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/registrations/{id}/ticket', name: 'registration_ticket', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function ticket(
        int $id,
        #[CurrentUser] ?User $user,
        RegistrationRepository $registrations,
        TicketPdfGenerator $pdfGenerator,
    ): Response {
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $registration = $registrations->find($id);
        if (!$registration instanceof Registration || $registration->getUser()->getId() !== $user->getId()) {
            throw $this->createAccessDeniedException();
        }
        if (null === $registration->getTicketToken()
            || !\in_array($registration->getStatus(), [Registration::STATUS_CONFIRMED, Registration::STATUS_PAID], true)) {
            throw $this->createNotFoundException('Billet introuvable.');
        }

        return new Response($pdfGenerator->generate($registration), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                ResponseHeaderBag::DISPOSITION_ATTACHMENT,
                'billet-eventflow.pdf',
            ),
        ]);
    }

    private function format(Registration $registration): array
    {
        $event = $registration->getEvent();

        return [
            'id' => $registration->getId(),
            'eventId' => $event->getId(),
            'eventTitle' => $event->getTitle(),
            'status' => $registration->getStatus(),
            'createdAt' => $registration->getCreatedAt()->format(DATE_ATOM),
        ];
    }
}
