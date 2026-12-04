<?php

namespace App\Tests\Api;

use App\Entity\Event;

/**
 * Test d'exemple : à imiter pour vos propres fonctionnalités
 * (ex. ticket 1 : « l'inscription est refusée quand la jauge est atteinte »).
 */
final class EventTest extends ApiTestCase
{
    public function testListingEventsRequiresAuthentication(): void
    {
        static::createClient()->request('GET', '/api/events');

        $this->assertResponseStatusCodeSame(401);
    }

    public function testLoginWithWrongPasswordIsRejected(): void
    {
        $this->createUser('alice@eventflow.test');

        static::createClient()->request('POST', '/api/login', [
            'json' => ['email' => 'alice@eventflow.test', 'password' => 'wrong'],
        ]);

        $this->assertResponseStatusCodeSame(401);
    }

    public function testAuthenticatedUserCanListEvents(): void
    {
        $this->createUser('alice@eventflow.test');
        $this->em->persist((new Event())
            ->setTitle('Soirée test')
            ->setLocation('Salle 101')
            ->setCapacity(10)
            ->setStartsAt(new \DateTimeImmutable('+1 week')));
        $this->em->flush();

        $client = $this->createAuthenticatedClient('alice@eventflow.test');
        $client->request('GET', '/api/events');

        $this->assertResponseIsSuccessful();
        $this->assertJsonContains([
            'totalItems' => 1,
            'member' => [['title' => 'Soirée test', 'capacity' => 10]],
        ]);
    }

    public function testSimpleUserCannotCreateEvent(): void
    {
        $this->createUser('alice@eventflow.test');

        $this->createAuthenticatedClient('alice@eventflow.test')->request('POST', '/api/events', [
            'json' => ['title' => 'Pirate', 'location' => 'Nulle part', 'capacity' => 5, 'startsAt' => '2030-01-01T10:00:00+00:00'],
            'headers' => ['Content-Type' => 'application/ld+json'],
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testRegistrationIsRejectedWhenEventIsFull(): void
    {
        $this->createUser('alice@eventflow.test');
        $this->createUser('bob@eventflow.test');
        $event = (new Event())
            ->setTitle('Atelier complet')
            ->setLocation('Salle 101')
            ->setCapacity(1)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        $this->createAuthenticatedClient('alice@eventflow.test')->request('POST', '/api/events/'.$event->getId().'/registrations');
        $this->assertResponseStatusCodeSame(201);

        $this->createAuthenticatedClient('bob@eventflow.test')->request('POST', '/api/events/'.$event->getId().'/registrations');
        $this->assertResponseStatusCodeSame(409);

        $this->createAuthenticatedClient('bob@eventflow.test')->request('GET', '/api/events');
        $this->assertJsonContains([
            'member' => [['title' => 'Atelier complet', 'remainingPlaces' => 0]],
        ]);
    }

    public function testUsersCanOnlySeeTheirOwnRegistrations(): void
    {
        $this->createUser('alice@eventflow.test');
        $this->createUser('bob@eventflow.test');
        $event = (new Event())
            ->setTitle('Soirée test')
            ->setLocation('Salle 101')
            ->setCapacity(10)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        $this->createAuthenticatedClient('alice@eventflow.test')->request('POST', '/api/events/'.$event->getId().'/registrations');
        $response = $this->createAuthenticatedClient('bob@eventflow.test')->request('GET', '/api/me/registrations');
        $this->assertResponseIsSuccessful();
        self::assertSame([], $response->toArray());

        $response = $this->createAuthenticatedClient('alice@eventflow.test')->request('GET', '/api/me/registrations');
        $this->assertResponseIsSuccessful();
        self::assertSame('Soirée test', $response->toArray()[0]['eventTitle']);
    }

    public function testRegistrationCannotBeCreatedTwiceAndCanBeCancelled(): void
    {
        $this->createUser('alice@eventflow.test');
        $event = (new Event())
            ->setTitle('Soirée test')
            ->setLocation('Salle 101')
            ->setCapacity(1)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();
        $client = $this->createAuthenticatedClient('alice@eventflow.test');

        $response = $client->request('POST', '/api/events/'.$event->getId().'/registrations');
        $registrationId = $response->toArray()['id'];
        $this->assertResponseStatusCodeSame(201);

        $client->request('POST', '/api/events/'.$event->getId().'/registrations');
        $this->assertResponseStatusCodeSame(409);

        $client->request('DELETE', '/api/registrations/'.$registrationId);
        $this->assertResponseStatusCodeSame(204);

        $client->request('POST', '/api/events/'.$event->getId().'/registrations');
        $this->assertResponseStatusCodeSame(201);
    }

    public function testRegistrationIsRejectedForPastEvent(): void
    {
        $this->createUser('alice@eventflow.test');
        $event = (new Event())
            ->setTitle('Événement passé')
            ->setLocation('Salle 101')
            ->setCapacity(10)
            ->setStartsAt(new \DateTimeImmutable('-1 day'));
        $this->em->persist($event);
        $this->em->flush();

        $this->createAuthenticatedClient('alice@eventflow.test')->request('POST', '/api/events/'.$event->getId().'/registrations');

        $this->assertResponseStatusCodeSame(409);
    }
}
