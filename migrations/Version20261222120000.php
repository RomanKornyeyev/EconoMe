<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Cabecera con ola personalizable (v1.9.0): user_settings.banner_preferences
 * guarda solo lo que el usuario cambia respecto a los valores por defecto. Sin
 * cambios, '[]': así quedan todas las filas existentes, con la ola estándar.
 */
final class Version20261222120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Añade banner_preferences (personalización de la cabecera con ola) a user_settings';
    }

    public function up(Schema $schema): void
    {
        // JSON no admite DEFAULT literal en MySQL 8: se añade nullable, se
        // rellena y después se endurece a NOT NULL. Un ADD … NOT NULL directo
        // dejaría las filas existentes sin un JSON válido, y Doctrine fallaría
        // al leerlas. Mismo patrón que completed_tours (Version20260712150322).
        $this->addSql('ALTER TABLE user_settings ADD banner_preferences JSON DEFAULT NULL');
        $this->addSql("UPDATE user_settings SET banner_preferences = '[]'");
        $this->addSql('ALTER TABLE user_settings MODIFY banner_preferences JSON NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user_settings DROP banner_preferences');
    }
}
