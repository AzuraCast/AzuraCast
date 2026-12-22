<?php

declare(strict_types=1);

namespace App\Entity\Migration;

use App\Entity\Attributes\StableMigration;
use Doctrine\DBAL\Schema\Schema;

#[StableMigration('0.24.2')]
#[StableMigration('0.24.3')]
final class Version20261208220721 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the "play only via playlist groups" option to schedule entries.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE station_schedules ADD play_only_via_groups TINYINT NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE station_schedules DROP play_only_via_groups');
    }
}
