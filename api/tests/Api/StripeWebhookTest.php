<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\StripeEventReceipt;
use App\Entity\User;
use App\Repository\RegistrationRepository;
use App\Service\PaymentGateway;
use Doctrine\ORM\EntityManagerInterface;

final class StripeWebhookTest extends ApiTestCase
{
    private const WEBHOOK_SECRET = 'whsec_test_secret_for_tests';

    public function testWebhookRejectsInvalidSignature(): void
    {
        static::createClient()->request('POST', '/api/webhooks/stripe', [
            'headers' => ['Stripe-Signature' => 't=1,v1=invalid'],
            'body' => '{}',
        ]);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testSignedCheckoutWebhookConfirmsRegistrationOnlyOnce(): void
    {
        $user = $this->createUser('alice@eventflow.test');
        $event = (new Event())
            ->setTitle('Concert')
            ->setLocation('Amphi A')
            ->setCapacity(10)
            ->setPrice(2500)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $registration = (new Registration($user, $event))
            ->setStatus(Registration::STATUS_PENDING)
            ->setCheckoutSessionId('cs_test_123');
        $this->em->persist($event);
        $this->em->persist($registration);
        $this->em->flush();

        $payload = $this->checkoutCompletedPayload((string) $registration->getId());
        $headers = ['Stripe-Signature' => $this->signature($payload)];
        $client = static::createClient();

        $client->request('POST', '/api/webhooks/stripe', ['headers' => $headers, 'body' => $payload]);
        $this->assertResponseIsSuccessful();
        $this->em->refresh($registration);
        self::assertSame(Registration::STATUS_PAID, $registration->getStatus());
        $ticketToken = $registration->getTicketToken();
        self::assertNotNull($ticketToken);

        $client->request('POST', '/api/webhooks/stripe', ['headers' => $headers, 'body' => $payload]);
        $this->assertResponseIsSuccessful();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertSame(1, $entityManager->getRepository(StripeEventReceipt::class)->count(['id' => 'evt_test_checkout']));
        self::assertSame($ticketToken, $entityManager->getRepository(Registration::class)->find($registration->getId())?->getTicketToken());
    }

    public function testUnavailableStripeReleasesPendingRegistration(): void
    {
        $this->createUser('alice@eventflow.test');
        $event = (new Event())
            ->setTitle('Concert')
            ->setLocation('Amphi A')
            ->setCapacity(1)
            ->setPrice(2500)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        $this->createAuthenticatedClient('alice@eventflow.test')->request('POST', '/api/events/'.$event->getId().'/registrations');
        $this->assertResponseStatusCodeSame(503);

        $response = $this->createAuthenticatedClient('alice@eventflow.test')->request('GET', '/api/me/registrations');
        self::assertSame([], $response->toArray());
        self::assertSame(
            Registration::STATUS_CANCELLED,
            $this->em->getRepository(Registration::class)->findOneBy([
                'user' => $this->em->getRepository(User::class)->findOneBy(['email' => 'alice@eventflow.test']),
                'event' => $event,
            ])?->getStatus(),
        );
    }

    public function testPaidRegistrationCreatesPendingReservationAndCheckoutUrl(): void
    {
        $this->createUser('alice@eventflow.test');
        $event = (new Event())
            ->setTitle('Concert')
            ->setLocation('Amphi A')
            ->setCapacity(1)
            ->setPrice(2500)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        $gateway = $this->createMock(PaymentGateway::class);
        $gateway->expects(self::once())
            ->method('createCheckoutSession')
            ->willReturn(['id' => 'cs_test_checkout', 'url' => 'https://checkout.stripe.test/session']);
        $client = static::createClient();
        $client->disableReboot();
        $login = $client->request('POST', '/api/login', [
            'json' => ['email' => 'alice@eventflow.test', 'password' => 'password'],
        ]);
        $client->setDefaultOptions(['auth_bearer' => $login->toArray()['token']]);
        self::getContainer()->set(PaymentGateway::class, $gateway);

        $response = $client->request('POST', '/api/events/'.$event->getId().'/registrations');

        $this->assertResponseStatusCodeSame(201);
        self::assertSame('https://checkout.stripe.test/session', $response->toArray()['checkoutUrl']);
        self::assertSame(
            Registration::STATUS_PENDING,
            $this->em->getRepository(Registration::class)->findOneBy(['event' => $event])?->getStatus(),
        );
        $client->request('GET', '/api/events');
        $this->assertJsonContains([
            'member' => [['title' => 'Concert', 'remainingPlaces' => 0]],
        ]);
    }

    public function testAbandonedPendingRegistrationExpires(): void
    {
        $user = $this->createUser('alice@eventflow.test');
        $event = (new Event())
            ->setTitle('Concert')
            ->setLocation('Amphi A')
            ->setCapacity(1)
            ->setPrice(2500)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $registration = (new Registration($user, $event))
            ->setStatus(Registration::STATUS_PENDING)
            ->setCreatedAt(new \DateTimeImmutable('-31 minutes'));
        $this->em->persist($event);
        $this->em->persist($registration);
        $this->em->flush();

        $expired = self::getContainer()->get(RegistrationRepository::class)->expirePendingBefore(new \DateTimeImmutable('-30 minutes'));
        $this->em->refresh($registration);

        self::assertSame(1, $expired);
        self::assertSame(Registration::STATUS_EXPIRED, $registration->getStatus());
    }

    private function checkoutCompletedPayload(string $registrationId): string
    {
        return json_encode([
            'id' => 'evt_test_checkout',
            'object' => 'event',
            'api_version' => '2025-08-27.basil',
            'created' => time(),
            'data' => [
                'object' => [
                    'id' => 'cs_test_123',
                    'object' => 'checkout.session',
                    'client_reference_id' => $registrationId,
                    'metadata' => ['registration_id' => $registrationId],
                    'mode' => 'payment',
                    'payment_status' => 'paid',
                    'status' => 'complete',
                ],
            ],
            'livemode' => false,
            'pending_webhooks' => 1,
            'type' => 'checkout.session.completed',
        ], JSON_THROW_ON_ERROR);
    }

    private function signature(string $payload): string
    {
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, self::WEBHOOK_SECRET);

        return 't='.$timestamp.',v1='.$signature;
    }
}
