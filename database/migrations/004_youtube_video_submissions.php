<?php
/**
 * Migrasi Dukungan Pengumpulan Tugas Video YouTube
 * Menambahkan kolom submission_type pada tasks dan tabel student_video_links
 */

return new class {
    public function up(PDO $pdo, string $driver): void {
        // 1. Tambahkan kolom submission_type ke tabel tasks
        try {
            if ($driver === 'mysql') {
                $col = $pdo->query("SHOW COLUMNS FROM tasks LIKE 'submission_type'")->fetch();
                if (empty($col)) {
                    $pdo->exec("ALTER TABLE tasks ADD COLUMN submission_type VARCHAR(32) DEFAULT 'file'");
                }
            } else {
                $cols = $pdo->query("PRAGMA table_info(tasks)")->fetchAll(PDO::FETCH_ASSOC);
                $names = array_column($cols, 'name');
                if (!in_array('submission_type', $names, true)) {
                    $pdo->exec("ALTER TABLE tasks ADD COLUMN submission_type VARCHAR(32) DEFAULT 'file'");
                }
            }
        } catch (Exception $e) {
            // Kolom mungkin sudah ada
        }

        // 2. Buat tabel student_video_links untuk menyimpan mapping NIM -> URL YouTube
        $pdo->exec("CREATE TABLE IF NOT EXISTS student_video_links (
            id_link VARCHAR(64) PRIMARY KEY,
            id_tugas VARCHAR(64) NOT NULL,
            id_kelas VARCHAR(64) NOT NULL,
            nim VARCHAR(64) NOT NULL,
            nama_mahasiswa VARCHAR(255) DEFAULT '',
            youtube_url TEXT NOT NULL,
            video_id VARCHAR(32) DEFAULT '',
            source VARCHAR(64) DEFAULT 'form_import',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");

        // 3. Indeks untuk pencarian cepat
        try {
            $pdo->exec("CREATE INDEX idx_video_links_task_class ON student_video_links(id_tugas, id_kelas)");
        } catch (Exception $e) {
            // Indeks mungkin sudah ada
        }
        try {
            $pdo->exec("CREATE INDEX idx_video_links_nim ON student_video_links(nim)");
        } catch (Exception $e) {
            // Indeks mungkin sudah ada
        }
    }
};
