<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Presupuestos (v1.6.0): eliminar pasa a ser un borrado lógico. El presupuesto
 * desaparece de la app (BudgetRepository filtra deleted_at) pero queda en la BD.
 */
final class Version20261203120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Añade budget.deleted_at (borrado lógico de presupuestos)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE budget ADD deleted_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE budget DROP deleted_at');
    }
}
