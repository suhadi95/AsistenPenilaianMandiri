<?php
/**
 * Migrasi Penambahan Kolom form_sheet_url pada Tabel tasks
 * Untuk mendukung pengaturan tautan Google Sheet bawaan saat membuat/mengedit tugas
 */

return new class {
    public function up(PDO $pdo, string $driver): void {
        try {
            if ($driver === 'mysql') {
                $col = $pdo->query("SHOW COLUMNS FROM tasks LIKE 'form_sheet_url'")->fetch();
                if (empty($col)) {
                    $pdo->exec("ALTER TABLE tasks ADD COLUMN form_sheet_url TEXT");
                }
            } else {
                $cols = $pdo->query("PRAGMA table_info(tasks)")->fetchAll(PDO::FETCH_ASSOC);
                $names = array_column($cols, 'name');
                if (!in_array('form_sheet_url', $names, true)) {
                    $pdo->exec("ALTER TABLE tasks ADD COLUMN form_sheet_url TEXT DEFAULT ''");
                }
            }
        } catch (Exception $e) {
            // Kolom mungkin sudah ada
        }
    }
};
