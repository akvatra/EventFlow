<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204150552 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add unique registration ticket tokens.';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE registration ADD ticket_token VARCHAR(64) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_62A8A7A77707C2B0 ON registration (ticket_token)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP INDEX UNIQ_62A8A7A77707C2B0');
        $this->addSql('ALTER TABLE registration DROP ticket_token');
    }
}
