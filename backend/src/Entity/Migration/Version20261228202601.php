<?php

declare(strict_types=1);

namespace App\Entity\Migration;

use Doctrine\DBAL\Schema\Schema;

final class Version20261228202601 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add "start_of_week" as customizable in user profile.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users ADD start_of_week INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users DROP start_of_week');
    }

}
