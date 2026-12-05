<?php

namespace App\Command;

use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Données de démo. Idempotent : peut être relancé sans rien dupliquer.
 * Exécuté automatiquement au démarrage du conteneur api.
 */
#[AsCommand(name: 'app:seed', description: 'Crée les comptes et événements de démonstration (idempotent)')]
final class SeedCommand
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
    ) {
    }

    public function __invoke(OutputInterface $output): int
    {
        $users = [
            ['user@eventflow.test', []],
            ['admin@eventflow.test', ['ROLE_ADMIN']],
            ['scanner@eventflow.test', ['ROLE_SCANNER']],
        ];
        foreach ($users as [$email, $roles]) {
            if ($this->em->getRepository(User::class)->findOneBy(['email' => $email])) {
                continue;
            }
            $user = (new User($email))->setRoles($roles);
            $user->setPassword($this->hasher->hashPassword($user, 'password'));
            $this->em->persist($user);
            $output->writeln("Utilisateur créé : $email / password");
        }

        $events = [
            [
                'Soirée jeux de société',
                'Salle polyvalente',
                30,
                '+7 days 19:00',
                'Découvrez de nouveaux jeux et partagez une soirée conviviale, quel que soit votre niveau.',
                0,
            ],
            [
                "Concert de l'orchestre étudiant",
                'Amphi A',
                200,
                '+14 days 20:30',
                'Un concert porté par les talents de l’orchestre étudiant.',
                0,
            ],
            [
                'Atelier réparation vélo',
                'Parking IUT',
                3,
                '+21 days 14:00',
                'Apprenez les gestes essentiels pour entretenir et réparer votre vélo.',
                0,
            ],
            [
                'Scène ouverte : musique & poésie',
                'Café des Arts',
                25,
                '+4 days 19:30',
                'Musiciens, poètes et curieux se retrouvent pour une soirée de découvertes.',
                500,
            ],
            [
                'Atelier cuisine du monde',
                'Maison des Associations',
                16,
                '+6 days 18:00',
                'Préparez ensemble des recettes inspirées de cuisines du monde.',
                1200,
            ],
            [
                'Balade photo en ville',
                'Place de la Mairie',
                20,
                '+9 days 10:00',
                'Partez à la découverte de la ville avec un regard neuf et votre appareil photo.',
                0,
            ],
            [
                'Théâtre : les coulisses',
                'Théâtre municipal',
                40,
                '+11 days 20:00',
                'Une pièce pleine de surprises interprétée par la troupe locale.',
                900,
            ],
            [
                'Yoga & détente au parc',
                'Parc des Bords de Loire',
                12,
                '+16 days 09:30',
                'Une séance accessible à tous pour commencer la journée en douceur.',
                0,
            ],
            [
                'Initiation à la programmation créative',
                'Médiathèque',
                18,
                '+18 days 14:00',
                'Créez vos premiers projets numériques dans un atelier ludique et accessible.',
                0,
            ],
            [
                'Concert jazz en acoustique',
                'Salle des Fêtes',
                45,
                '+23 days 20:30',
                'Une soirée jazz intimiste avec des artistes de la région.',
                1500,
            ],
            [
                'Vide-dressing solidaire',
                'Halle du Marché',
                35,
                '+25 days 10:00',
                'Chinez des vêtements de seconde main et soutenez une association locale.',
                0,
            ],
            [
                'Escape game : mystère au campus',
                'Bâtiment B',
                10,
                '+28 days 16:00',
                'Formez une équipe, résolvez les énigmes et levez le voile sur le mystère.',
                600,
            ],
        ];
        $createdEvents = 0;
        $reducedCapacities = 0;
        foreach ($events as [$title, $location, $capacity, $when, $description, $price]) {
            $existingEvent = $this->em->getRepository(Event::class)->findOneBy(['title' => $title]);
            if ($existingEvent) {
                if ($existingEvent->getCapacity() > $capacity) {
                    $existingEvent->setCapacity($capacity);
                    ++$reducedCapacities;
                }

                continue;
            }

            $this->em->persist((new Event())
                ->setTitle($title)
                ->setDescription($description)
                ->setLocation($location)
                ->setCapacity($capacity)
                ->setStartsAt(new \DateTimeImmutable($when))
                ->setPrice($price));
            ++$createdEvents;
        }
        if ($createdEvents > 0) {
            $output->writeln($createdEvents.' événements créés');
        }
        if ($reducedCapacities > 0) {
            $output->writeln($reducedCapacities.' jauges réduites');
        }

        $this->em->flush();

        $demoAttendees = [];
        for ($number = 1; $number <= 8; ++$number) {
            $email = sprintf('demo-attendee-%02d@eventflow.test', $number);
            $attendee = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
            if (!$attendee instanceof User) {
                $attendee = new User($email);
                $attendee->setPassword($this->hasher->hashPassword($attendee, bin2hex(random_bytes(32))));
                $this->em->persist($attendee);
            }
            $demoAttendees[] = $attendee;
        }

        $reservationPlan = [
            ['Soirée jeux de société', 5],
            ["Concert de l'orchestre étudiant", 8],
            ['Atelier réparation vélo', 2],
            ['Yoga & détente au parc', 3],
            ['Vide-dressing solidaire', 6],
        ];
        $createdReservations = 0;
        foreach ($reservationPlan as [$eventTitle, $seats]) {
            $event = $this->em->getRepository(Event::class)->findOneBy(['title' => $eventTitle]);
            if (!$event instanceof Event) {
                throw new \LogicException(sprintf('The demo event "%s" was not created.', $eventTitle));
            }

            for ($number = 0; $number < $seats; ++$number) {
                $attendee = $demoAttendees[$number];
                $registration = $this->em->getRepository(Registration::class)->findOneBy([
                    'user' => $attendee,
                    'event' => $event,
                ]);
                if ($registration instanceof Registration) {
                    if (null === $registration->getTicketToken()) {
                        $registration->setTicketToken(bin2hex(random_bytes(32)));
                        ++$createdReservations;
                    }

                    continue;
                }

                $registration = (new Registration($attendee, $event))
                    ->setStatus(Registration::STATUS_CONFIRMED)
                    ->setTicketToken(bin2hex(random_bytes(32)));
                $this->em->persist($registration);
                ++$createdReservations;
            }
        }
        if ($createdReservations > 0) {
            $this->em->flush();
            $output->writeln($createdReservations.' réservations de démonstration créées');
        }

        return Command::SUCCESS;
    }
}
