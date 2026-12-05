<?php

namespace App\Repository;

use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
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

    public function expirePendingBefore(\DateTimeImmutable $cutoff): int
    {
        return $this->createQueryBuilder('registration')
            ->update()
            ->set('registration.status', ':expired')
            ->andWhere('registration.status = :pending')
            ->andWhere('registration.createdAt <= :cutoff')
            ->setParameter('expired', Registration::STATUS_EXPIRED)
            ->setParameter('pending', Registration::STATUS_PENDING)
            ->setParameter('cutoff', $cutoff)
            ->getQuery()
            ->execute();
    }

    public function markTicketScanned(string $ticketToken, \DateTimeImmutable $scannedAt): int
    {
        return $this->createQueryBuilder('registration')
            ->update()
            ->set('registration.scannedAt', ':scannedAt')
            ->andWhere('registration.ticketToken = :ticketToken')
            ->andWhere('registration.status IN (:validStatuses)')
            ->andWhere('registration.scannedAt IS NULL')
            ->setParameter('scannedAt', $scannedAt)
            ->setParameter('ticketToken', $ticketToken)
            ->setParameter('validStatuses', [Registration::STATUS_CONFIRMED, Registration::STATUS_PAID])
            ->getQuery()
            ->execute();
    }

    public function findFreshByTicketToken(string $ticketToken): ?Registration
    {
        return $this->createQueryBuilder('registration')
            ->andWhere('registration.ticketToken = :ticketToken')
            ->setParameter('ticketToken', $ticketToken)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }
}
