<?php
/**
 * @fileoverview Layanan Pengelolaan & Impor Link Video YouTube Mahasiswa (dari Google Form / Google Sheets / CSV)
 */

require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Helper.php';
require_once __DIR__ . '/GeminiService.php';

class YouTubeSubmissionService {

    /**
     * Mengambil daftar link video mahasiswa untuk tugas & kelas tertentu
     */
    public static function getLinksForClass(string $taskId, string $classId): array {
        return Database::fetchAll(
            "SELECT * FROM student_video_links WHERE id_tugas = ? AND id_kelas = ? ORDER BY nim ASC",
            [$taskId, $classId]
        );
    }

    /**
     * Mengambil data submission video YouTube untuk 1 mahasiswa (dipakai saat GradingService::gradeStudent)
     */
    public static function getStudentVideoSubmission(string $taskId, string $classId, string $nim): array {
        $row = Database::fetchOne(
            "SELECT * FROM student_video_links WHERE id_tugas = ? AND id_kelas = ? AND LOWER(TRIM(nim)) = LOWER(TRIM(?)) LIMIT 1",
            [$taskId, $classId, $nim]
        );

        if (!$row || empty($row['youtube_url'])) {
            return [
                'success' => false,
                'message' => "Mahasiswa belum mengumpulkan link video YouTube (tidak ditemukan di daftar link tugas ini)."
            ];
        }

        $parsed = GeminiService::parseYouTubeUrl($row['youtube_url']);
        if (!$parsed) {
            return [
                'success' => false,
                'message' => "Link YouTube mahasiswa tidak valid: " . $row['youtube_url']
            ];
        }

        return [
            'success'      => true,
            'isYouTube'    => true,
            'isTextOnly'   => false,
            'youtubeUrl'   => $parsed['normalizedUrl'],
            'videoId'      => $parsed['videoId'],
            'fileName'     => 'YouTube: ' . $parsed['videoId'],
            'driveFileUrl' => $parsed['normalizedUrl']
        ];
    }

    /**
     * Menyimpan / memperbarui link video mahasiswa secara satuan atau batch
     */
    public static function saveVideoLinks(string $taskId, string $classId, array $entries, string $source = 'form_import'): array {
        $saved = 0;
        $updated = 0;

        foreach ($entries as $entry) {
            $nim = trim($entry['nim'] ?? '');
            $nama = trim($entry['nama'] ?? $entry['nama_mahasiswa'] ?? '');
            $rawUrl = trim($entry['youtube_url'] ?? $entry['url'] ?? '');

            if (empty($nim) || empty($rawUrl)) {
                continue;
            }

            $parsed = GeminiService::parseYouTubeUrl($rawUrl);
            if (!$parsed) {
                continue;
            }

            $existing = Database::fetchOne(
                "SELECT id_link FROM student_video_links WHERE id_tugas = ? AND id_kelas = ? AND LOWER(TRIM(nim)) = LOWER(TRIM(?)) LIMIT 1",
                [$taskId, $classId, $nim]
            );

            $now = date('Y-m-d H:i:s');
            if ($existing) {
                Database::execute(
                    "UPDATE student_video_links SET nama_mahasiswa = ?, youtube_url = ?, video_id = ?, source = ?, updated_at = ? WHERE id_link = ?",
                    [$nama, $parsed['normalizedUrl'], $parsed['videoId'], $source, $now, $existing['id_link']]
                );
                $updated++;
            } else {
                Database::execute(
                    "INSERT INTO student_video_links (id_link, id_tugas, id_kelas, nim, nama_mahasiswa, youtube_url, video_id, source, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [Helper::generateId('yt'), $taskId, $classId, $nim, $nama, $parsed['normalizedUrl'], $parsed['videoId'], $source, $now, $now]
                );
                $saved++;
            }
        }

        return [
            'saved'   => $saved,
            'updated' => $updated,
            'total'   => $saved + $updated
        ];
    }

    /**
     * Menghapus link video mahasiswa tertentu
     */
    public static function deleteStudentLink(string $taskId, string $classId, string $nim): bool {
        return Database::execute(
            "DELETE FROM student_video_links WHERE id_tugas = ? AND id_kelas = ? AND LOWER(TRIM(nim)) = LOWER(TRIM(?))",
            [$taskId, $classId, $nim]
        );
    }

    /**
     * Mengunduh CSV dari URL Google Sheets (mendukung sheet publik atau akses via OAuth jika tersedia)
     */
    public static function fetchGoogleSheetCsv(string $sheetUrl, ?string $userId = null): array {
        $sheetUrl = trim($sheetUrl);
        if (!preg_match('/spreadsheets\/d\/([a-zA-Z0-9_-]+)/i', $sheetUrl, $matches)) {
            throw new Exception('URL Google Sheets tidak valid. Pastikan URL mengandung /spreadsheets/d/ID_SPREADSHEET.');
        }

        $spreadsheetId = $matches[1];
        $gid = '';
        if (preg_match('/[#&?]gid=([0-9]+)/i', $sheetUrl, $gidMatch)) {
            $gid = $gidMatch[1];
        }

        $exportUrl = "https://docs.google.com/spreadsheets/d/{$spreadsheetId}/export?format=csv";
        if ($gid !== '') {
            $exportUrl .= "&gid={$gid}";
        }

        $headers = ['Accept: text/csv'];
        // Coba gunakan token OAuth Google Drive jika pengguna sudah menghubungkan akun
        if (class_exists('GoogleDriveService')) {
            try {
                $token = GoogleDriveService::getValidAccessToken($userId);
                if (!empty($token)) {
                    $headers[] = 'Authorization: Bearer ' . $token;
                }
            } catch (Exception $e) {
                // Abaikan jika OAuth belum terhubung, lanjutkan akses publik
            }
        }

        $ch = curl_init($exportUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_SSL_VERIFYPEER => false
        ]);

        $body = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            throw new Exception("Gagal menghubungi Google Sheets: {$curlError}");
        }

        // Jika masih diminta login HTML (halaman sign-in Google)
        if ($httpCode !== 200 || stripos(substr((string)$body, 0, 500), '<html') !== false || stripos(substr((string)$body, 0, 500), '<!doctype html') !== false) {
            throw new Exception(
                'Google Sheets tidak dapat diakses (HTTP ' . $httpCode . '). Pastikan akses berbagi Sheet diset "Siapa saja yang memiliki link dapat melihat (Viewer)" atau hubungkan akun Google Anda di Pengaturan, lalu coba lagi — atau unduh sebagai file CSV dari Google Sheets.'
            );
        }

        return [
            'spreadsheetId' => $spreadsheetId,
            'csvContent'    => (string)$body
        ];
    }

    /**
     * Mem-parsing teks CSV (hasil Google Form / Google Sheets) dan mencocokkan dengan daftar mahasiswa di kelas
     */
    public static function parseAndMatchCsv(string $csvContent, string $taskId, string $classId): array {
        // Hapus UTF-8 BOM jika ada
        $csvContent = preg_replace('/^\xEF\xBB\xBF/', '', $csvContent);
        $lines = preg_split("/\r\n|\n|\r/", trim($csvContent));
        $lines = array_values(array_filter($lines, fn($l) => trim($l) !== ''));

        if (count($lines) < 2) {
            throw new Exception('File CSV kosong atau tidak memiliki baris data (minimal harus ada baris header dan 1 baris data).');
        }

        // Deteksi delimiter (, atau ;)
        $firstLine = $lines[0];
        $commaCount = substr_count($firstLine, ',');
        $semiCount = substr_count($firstLine, ';');
        $delimiter = ($semiCount > $commaCount) ? ';' : ',';

        $rows = [];
        foreach ($lines as $line) {
            $rows[] = str_getcsv($line, $delimiter);
        }

        $headers = array_map(fn($h) => strtolower(trim((string)$h)), $rows[0]);
        $nimCol = null;
        $nameCol = null;
        $urlCol = null;

        // 1. Deteksi kolom berdasarkan nama header Google Form
        foreach ($headers as $idx => $h) {
            if ($nimCol === null && (str_contains($h, 'nim') || str_contains($h, 'npm') || str_contains($h, 'nrp') || str_contains($h, 'nobp') || str_contains($h, 'id mahasiswa'))) {
                $nimCol = $idx;
            }
            if ($nameCol === null && (str_contains($h, 'nama') || str_contains($h, 'name'))) {
                $nameCol = $idx;
            }
            if ($urlCol === null && (str_contains($h, 'youtube') || str_contains($h, 'video') || str_contains($h, 'link') || str_contains($h, 'url') || str_contains($h, 'tautan'))) {
                $urlCol = $idx;
            }
        }

        // 2. Fallback deteksi kolom URL dari isi baris pertama data jika header tidak eksplisit
        if ($urlCol === null) {
            for ($r = 1; $r < min(count($rows), 5); $r++) {
                foreach ($rows[$r] as $idx => $val) {
                    if (GeminiService::parseYouTubeUrl((string)$val) !== null) {
                        $urlCol = $idx;
                        break 2;
                    }
                }
            }
        }

        if ($urlCol === null) {
            throw new Exception('Kolom Link YouTube tidak ditemukan pada CSV. Pastikan terdapat kolom berisi URL YouTube (youtube.com / youtu.be).');
        }

        // Ambil daftar mahasiswa kelas untuk pencocokan
        $students = Database::fetchAll(
            "SELECT nim, nama_mahasiswa FROM students WHERE id_kelas = ?",
            [$classId]
        );

        $studentByNim = [];
        $studentBySanitizedNim = [];
        foreach ($students as $st) {
            $n = strtolower(trim($st['nim']));
            $studentByNim[$n] = $st;
            $san = preg_replace('/[^0-9a-z]/', '', $n);
            if ($san !== '') {
                $studentBySanitizedNim[$san] = $st;
            }
        }

        $matchedByNim = []; // Gunakan NIM sebagai key agar jika mahasiswa isi form >1x, yang terbaru menimpa yang lama
        $unmatchedRows = [];
        $invalidUrlRows = [];

        for ($r = 1; $r < count($rows); $r++) {
            $row = $rows[$r];
            $rawUrl = trim((string)($row[$urlCol] ?? ''));
            if ($rawUrl === '') {
                continue;
            }

            $parsedYt = GeminiService::parseYouTubeUrl($rawUrl);
            if (!$parsedYt) {
                $invalidUrlRows[] = [
                    'row' => $r + 1,
                    'url' => $rawUrl,
                    'nim' => $nimCol !== null ? trim((string)($row[$nimCol] ?? '')) : ''
                ];
                continue;
            }

            $rawNim = $nimCol !== null ? trim((string)($row[$nimCol] ?? '')) : '';
            $rawNama = $nameCol !== null ? trim((string)($row[$nameCol] ?? '')) : '';

            $matchedStudent = null;

            // Cocokkan via NIM
            if ($rawNim !== '') {
                $lowerNim = strtolower($rawNim);
                $sanNim = preg_replace('/[^0-9a-z]/', '', $lowerNim);
                if (isset($studentByNim[$lowerNim])) {
                    $matchedStudent = $studentByNim[$lowerNim];
                } elseif ($sanNim !== '' && isset($studentBySanitizedNim[$sanNim])) {
                    $matchedStudent = $studentBySanitizedNim[$sanNim];
                }
            }

            // Fallback cocokkan via Nama jika NIM kosong atau tidak ketemu
            if ($matchedStudent === null && $rawNama !== '') {
                $lowerNama = strtolower($rawNama);
                $bestScore = 0;
                foreach ($students as $st) {
                    $stNama = strtolower(trim($st['nama_mahasiswa']));
                    if ($stNama === $lowerNama) {
                        $matchedStudent = $st;
                        break;
                    }
                    similar_text($lowerNama, $stNama, $pct);
                    if ($pct > 82 && $pct > $bestScore) {
                        $bestScore = $pct;
                        $matchedStudent = $st;
                    }
                }
            }

            if ($matchedStudent) {
                $matchedByNim[$matchedStudent['nim']] = [
                    'nim'         => $matchedStudent['nim'],
                    'nama'        => $matchedStudent['nama_mahasiswa'],
                    'youtube_url' => $parsedYt['normalizedUrl'],
                    'video_id'    => $parsedYt['videoId']
                ];
            } else {
                $unmatchedRows[] = [
                    'row'  => $r + 1,
                    'nim'  => $rawNim,
                    'nama' => $rawNama,
                    'url'  => $parsedYt['normalizedUrl']
                ];
            }
        }

        return [
            'matched'         => array_values($matchedByNim),
            'unmatched'       => $unmatchedRows,
            'invalidUrls'     => $invalidUrlRows,
            'totalRowsParsed' => count($rows) - 1
        ];
    }
}
