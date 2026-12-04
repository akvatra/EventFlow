<?php

namespace App\Controller;

use App\Service\StripeWebhookHandler;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class StripeWebhookController
{
    #[Route('/api/webhooks/stripe', name: 'stripe_webhook', methods: ['POST'])]
    public function __invoke(Request $request, StripeWebhookHandler $handler): JsonResponse
    {
        $handler->handle($request->getContent(), $request->headers->get('Stripe-Signature', ''));

        return new JsonResponse(['received' => true], Response::HTTP_OK);
    }
}
