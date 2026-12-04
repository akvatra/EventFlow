<?php

namespace App\Command;

use App\Repository\RegistrationRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:registrations:expire-pending',
    description: 'Libère les places réservées par des paiements abandonnés depuis plus de 30 minutes',
)]
final class ExpirePendingRegistrationsCommand extends Command
{
    public function __construct(private readonly RegistrationRepository $registrations)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $cutoff = new \DateTimeImmutable('-30 minutes');
        $expired = $this->registrations->expirePendingBefore($cutoff);
        $output->writeln(sprintf('%d réservation(s) expirée(s).', $expired));

        return Command::SUCCESS;
    }
}
