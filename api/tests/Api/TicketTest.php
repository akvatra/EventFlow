<?php

namespace App\Tests\Api;

use App\Entity\Event;
use App\Entity\Registration;
use App\Message\GenerateTicket;
use App\MessageHandler\GenerateTicketHandler;
use App\Repository\RegistrationRepository;
use App\Service\TicketPdfGenerator;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

final class TicketTest extends ApiTestCase
{
    public function testFreeRegistrationQueuesTicketGeneration(): void
    {
        $this->createUser('alice@eventflow.test');
        $event = (new Event())
            ->setTitle('Concert')
            ->setLocation('Amphi A')
            ->setCapacity(10)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $this->em->persist($event);
        $this->em->flush();

        $response = $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('POST', '/api/events/'.$event->getId().'/registrations');

        $this->assertResponseStatusCodeSame(201);
        $transport = self::getContainer()->get('messenger.transport.async');
        $registration = $this->em->getRepository(Registration::class)->find($response->toArray()['id']);
        self::assertInstanceOf(Registration::class, $registration);
        self::assertSame(64, strlen((string) $registration->getTicketToken()));
        self::assertCount(1, $transport->getSent());
        self::assertInstanceOf(GenerateTicket::class, $transport->getSent()[0]->getMessage());
    }

    public function testParticipantCanDownloadTicketButAnotherUserCannot(): void
    {
        $user = $this->createUser('alice@eventflow.test');
        $this->createUser('bob@eventflow.test');
        $event = (new Event())
            ->setTitle('Concert')
            ->setLocation('Amphi A')
            ->setCapacity(10)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $registration = (new Registration($user, $event))
            ->setTicketToken(str_repeat('a', 64));
        $this->em->persist($event);
        $this->em->persist($registration);
        $this->em->flush();

        $this->createAuthenticatedClient('bob@eventflow.test')
            ->request('GET', '/api/registrations/'.$registration->getId().'/ticket');
        $this->assertResponseStatusCodeSame(403);

        $response = $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('GET', '/api/registrations/'.$registration->getId().'/ticket');
        $this->assertResponseIsSuccessful();
        self::assertSame('application/pdf', $response->getHeaders()['content-type'][0]);
        self::assertStringStartsWith('%PDF-', $response->getContent(false));
    }

    public function testScannerCanValidateATicketOnlyOnce(): void
    {
        $user = $this->createUser('alice@eventflow.test');
        $this->createUser('scanner@eventflow.test', roles: ['ROLE_SCANNER']);
        $this->createUser('admin@eventflow.test', roles: ['ROLE_ADMIN']);
        $event = (new Event())
            ->setTitle('Concert')
            ->setLocation('Amphi A')
            ->setCapacity(10)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $registration = (new Registration($user, $event))
            ->setTicketToken(str_repeat('c', 64));
        $this->em->persist($event);
        $this->em->persist($registration);
        $this->em->flush();

        $scanner = $this->createAuthenticatedClient('scanner@eventflow.test');
        $firstResponse = $scanner->request('POST', '/api/tickets/scan', [
            'json' => ['token' => str_repeat('c', 64)],
        ]);
        $this->assertResponseIsSuccessful();
        self::assertSame('valid', $firstResponse->toArray()['status']);
        $firstScannedAt = $firstResponse->toArray()['scannedAt'];

        $secondResponse = $scanner->request('POST', '/api/tickets/scan', [
            'json' => ['token' => str_repeat('c', 64)],
        ]);
        $this->assertResponseIsSuccessful();
        self::assertSame('already_used', $secondResponse->toArray()['status']);
        self::assertSame($firstScannedAt, $secondResponse->toArray()['scannedAt']);

        $this->createAuthenticatedClient('admin@eventflow.test')
            ->request('POST', '/api/tickets/scan', ['json' => ['token' => str_repeat('f', 64)]]);
        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['status' => 'unknown', 'scannedAt' => null]);
    }

    public function testTicketScanIsForbiddenForRegularUsers(): void
    {
        $this->createUser('alice@eventflow.test');

        $this->createAuthenticatedClient('alice@eventflow.test')
            ->request('POST', '/api/tickets/scan', ['json' => ['token' => str_repeat('c', 64)]]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testTicketHandlerAttachesGeneratedPdfToEmail(): void
    {
        $user = $this->createUser('alice@eventflow.test');
        $event = (new Event())
            ->setTitle('Concert')
            ->setLocation('Amphi A')
            ->setCapacity(10)
            ->setStartsAt(new \DateTimeImmutable('+1 week'));
        $registration = (new Registration($user, $event))
            ->setTicketToken(str_repeat('b', 64));
        $this->em->persist($event);
        $this->em->persist($registration);
        $this->em->flush();

        $pdfGenerator = self::getContainer()->get(TicketPdfGenerator::class);
        $pdf = $pdfGenerator->generate($registration);
        self::assertStringStartsWith('%PDF-', $pdf);

        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())
            ->method('send')
            ->with(self::callback(static function (Email $email): bool {
                self::assertSame('alice@eventflow.test', $email->getTo()[0]->getAddress());
                self::assertCount(1, $email->getAttachments());
                self::assertSame('application', $email->getAttachments()[0]->getMediaType());
                self::assertSame('pdf', $email->getAttachments()[0]->getMediaSubtype());

                return true;
            }));

        $handler = new GenerateTicketHandler(
            self::getContainer()->get(RegistrationRepository::class),
            $pdfGenerator,
            $mailer,
        );
        $handler(new GenerateTicket((int) $registration->getId()));
    }
}
