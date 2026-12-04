<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute les prix, les sessions Stripe et le registre idempotent des webhooks';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event ADD COLUMN IF NOT EXISTS price INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE event ALTER price DROP DEFAULT');
        $this->addSql('ALTER TABLE registration ADD COLUMN IF NOT EXISTS checkout_session_id VARCHAR(255) DEFAULT NULL');
        $this->addSql('CREATE TABLE IF NOT EXISTS stripe_event_receipt (id VARCHAR(255) NOT NULL, type VARCHAR(100) NOT NULL, received_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY(id))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE stripe_event_receipt');
        $this->addSql('ALTER TABLE registration DROP checkout_session_id');
        $this->addSql('ALTER TABLE event DROP price');
    }
}
