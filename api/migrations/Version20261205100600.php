<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205100600 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record the first scan time for each ticket.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE registration ADD COLUMN IF NOT EXISTS scanned_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE registration DROP COLUMN IF EXISTS scanned_at');
    }
}
