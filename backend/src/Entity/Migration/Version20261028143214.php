<?php

declare(strict_types=1);

namespace App\Entity\Migration;

use App\Entity\Attributes\AfterStableRelease;
use Doctrine\DBAL\Schema\Schema;

#[AfterStableRelease('0.24.1')]
final class Version20261028143214 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Replace remote URL playlist buffer with play length';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE station_playlists ADD remote_play_minutes SMALLINT DEFAULT 15 NOT NULL, DROP remote_timeout');

        // Keeps pre-existing remote playlists at an hour which is closer to their old always-on behaviour
        $this->addSql("UPDATE station_playlists SET remote_play_minutes = 60 WHERE source = 'remote_url'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE station_playlists ADD remote_timeout SMALLINT NOT NULL, DROP remote_play_minutes');
    }
}
