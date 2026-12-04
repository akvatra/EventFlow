<?php

namespace App\Service;

use App\Entity\Registration;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class StripeCheckoutService implements PaymentGateway
{
    public function __construct(
        #[Autowire('%env(STRIPE_SECRET_KEY)%')]
        private readonly string $secretKey,
        #[Autowire('%env(FRONT_URL)%')]
        private readonly string $frontUrl,
    ) {
    }

    /** @return array{id: string, url: string} */
    public function createCheckoutSession(Registration $registration): array
    {
        if (!str_starts_with($this->secretKey, 'sk_test_')) {
            throw new ServiceUnavailableHttpException(null, 'Configurez une clé Stripe de test pour activer le paiement.');
        }

        $event = $registration->getEvent();
        $registrationId = (string) $registration->getId();
        $baseUrl = rtrim($this->frontUrl, '/').'/events?';

        try {
            $session = (new StripeClient($this->secretKey))->checkout->sessions->create([
                'mode' => 'payment',
                'client_reference_id' => $registrationId,
                'metadata' => ['registration_id' => $registrationId],
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => 'eur',
                        'unit_amount' => $event->getPrice(),
                        'product_data' => ['name' => $event->getTitle()],
                    ],
                ]],
                'success_url' => $baseUrl.'checkout=success&session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => $baseUrl.'checkout=cancelled&registrationId='.$registrationId,
                'expires_at' => time() + 1800,
            ], ['idempotency_key' => 'registration-'.$registrationId.'-'.$registration->getCreatedAt()->format('Uu')]);
        } catch (ApiErrorException $exception) {
            throw new ServiceUnavailableHttpException(null, 'Le paiement est temporairement indisponible. Réessayez plus tard.', $exception);
        }

        if (!\is_string($session->id) || !\is_string($session->url)) {
            throw new ServiceUnavailableHttpException(null, 'Stripe n’a pas pu créer la session de paiement.');
        }

        return ['id' => $session->id, 'url' => $session->url];
    }
}
