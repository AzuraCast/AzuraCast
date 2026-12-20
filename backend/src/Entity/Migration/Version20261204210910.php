<?php

declare(strict_types=1);

namespace App\Entity\Migration;

use Doctrine\DBAL\Schema\Schema;

final class Version20261204210910 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track the schedule window start of each station queue row and song history entry.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE station_queue ADD timestamp_schedule_start DATETIME(6) DEFAULT NULL');
        $this->addSql('ALTER TABLE song_history ADD timestamp_schedule_start DATETIME(6) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE station_queue DROP timestamp_schedule_start');
        $this->addSql('ALTER TABLE song_history DROP timestamp_schedule_start');
    }
}
