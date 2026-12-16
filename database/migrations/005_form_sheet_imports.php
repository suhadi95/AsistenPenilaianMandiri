<?php
/**
 * Migrasi Penyimpanan Tautan Google Sheet (Google Form Upload File) per Tugas & Kelas
 */

return new class {
    public function up(PDO $pdo, string $driver): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS task_class_form_sheets (
            id_sheet VARCHAR(64) PRIMARY KEY,
            id_tugas VARCHAR(64) NOT NULL,
            id_kelas VARCHAR(64) NOT NULL,
            sheet_url TEXT NOT NULL,
            last_imported_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");

        try {
            $pdo->exec("CREATE UNIQUE INDEX idx_form_sheets_task_class ON task_class_form_sheets(id_tugas, id_kelas)");
        } catch (Exception $e) {
            // Indeks mungkin sudah ada
        }
    }
};
