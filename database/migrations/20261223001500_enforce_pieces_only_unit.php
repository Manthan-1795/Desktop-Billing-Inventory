<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class EnforcePiecesOnlyUnit extends AbstractMigration
{
    public function up(): void
    {
        $pdo = $this->getAdapter()->getConnection();

        $stmt = $pdo->query("SELECT id FROM units WHERE LOWER(short_name) = 'pcs' ORDER BY id ASC LIMIT 1");
        $pcsId = $stmt ? $stmt->fetchColumn() : false;

        if (!$pcsId) {
            $insert = $pdo->prepare(
                "INSERT INTO units (name, short_name, allow_decimal, is_active) VALUES ('Pieces', 'pcs', 0, 1)"
            );
            $insert->execute();
            $pcsId = (int) $pdo->lastInsertId();
        } else {
            $pcsId = (int) $pcsId;
            $updatePcs = $pdo->prepare(
                "UPDATE units SET name = 'Pieces', short_name = 'pcs', allow_decimal = 0, is_active = 1 WHERE id = ?"
            );
            $updatePcs->execute([$pcsId]);
        }

        // Safely migrate all products to Pieces (pcs) without modifying stock quantities or historical snapshots
        $migrateProducts = $pdo->prepare('UPDATE products SET unit_id = ? WHERE unit_id != ?');
        $migrateProducts->execute([$pcsId, $pcsId]);

        // Deactivate all other units rather than deleting to preserve referential integrity
        $deactivateOthers = $pdo->prepare('UPDATE units SET is_active = 0 WHERE id != ?');
        $deactivateOthers->execute([$pcsId]);
    }

    public function down(): void
    {
        // Non-destructive: do not reactivate obsolete units or alter product unit assignments
    }
}
