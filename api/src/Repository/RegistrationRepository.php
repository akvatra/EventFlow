<?php

namespace App\Repository;

use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Registration>
 */
class RegistrationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Registration::class);
    }

    public function countActiveForEvent(Event $event): int
    {
        return (int) $this->createQueryBuilder('registration')
            ->select('COUNT(registration.id)')
            ->andWhere('registration.event = :event')
            ->andWhere('registration.status NOT IN (:inactive)')
            ->setParameter('event', $event)
            ->setParameter('inactive', [Registration::STATUS_CANCELLED, Registration::STATUS_EXPIRED])
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** @return list<Registration> */
    public function findActiveForUser(User $user): array
    {
        return $this->createQueryBuilder('registration')
            ->addSelect('event')
            ->join('registration.event', 'event')
            ->andWhere('registration.user = :user')
            ->andWhere('registration.status NOT IN (:inactive)')
            ->setParameter('user', $user)
            ->setParameter('inactive', [Registration::STATUS_CANCELLED, Registration::STATUS_EXPIRED])
            ->orderBy('event.startsAt', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
