<?php
/**
 * @fileoverview Layanan Impor & Pengunduhan Berkas Tugas Mahasiswa dari Google Sheet (Google Form: Nama + Upload File)
 */

require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Helper.php';
require_once __DIR__ . '/FileService.php';
require_once __DIR__ . '/GoogleDriveService.php';
require_once __DIR__ . '/YouTubeSubmissionService.php';

class FormFileSubmissionService {

    /**
     * Mengambil URL Google Sheet terakhir yang tersimpan untuk tugas & kelas tertentu,
     * atau fallback ke URL Google Sheet bawaan pada pengaturan tugas (Kelola Tugas)
     */
    public static function getSavedSheetUrl(string $taskId, string $classId): string {
        try {
            $row = Database::fetchOne(
                "SELECT sheet_url FROM task_class_form_sheets WHERE id_tugas = ? AND id_kelas = ? LIMIT 1",
                [$taskId, $classId]
            );
            $classUrl = trim((string)($row['sheet_url'] ?? ''));
            if ($classUrl !== '') {
                return $classUrl;
            }
        } catch (Throwable $e) {
            // Lanjutkan fallback ke tabel tasks
        }

        try {
            $taskRow = Database::fetchOne(
                "SELECT form_sheet_url FROM tasks WHERE id_tugas = ? LIMIT 1",
                [$taskId]
            );
            return trim((string)($taskRow['form_sheet_url'] ?? ''));
        } catch (Throwable $e) {
            return '';
        }
    }

    /**
     * Menyimpan / memperbarui URL Google Sheet untuk tugas & kelas tertentu
     */
    public static function saveSheetUrl(string $taskId, string $classId, string $sheetUrl): void {
        $sheetUrl = trim($sheetUrl);
        if ($sheetUrl === '') return;

        $now = date('Y-m-d H:i:s');
        try {
            $existing = Database::fetchOne(
                "SELECT id_sheet FROM task_class_form_sheets WHERE id_tugas = ? AND id_kelas = ? LIMIT 1",
                [$taskId, $classId]
            );
            if ($existing) {
                Database::execute(
                    "UPDATE task_class_form_sheets SET sheet_url = ?, last_imported_at = ?, updated_at = ? WHERE id_sheet = ?",
                    [$sheetUrl, $now, $now, $existing['id_sheet']]
                );
            } else {
                Database::execute(
                    "INSERT INTO task_class_form_sheets (id_sheet, id_tugas, id_kelas, sheet_url, last_imported_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)",
                    [Helper::generateId('fs'), $taskId, $classId, $sheetUrl, $now, $now]
                );
            }
        } catch (Throwable $e) {
            // Jangan gagalkan proses impor jika tabel belum bermigrasi
        }
    }

    /**
     * Mengekstrak daftar Google Drive File ID & URL dari isi sel Google Sheet.
     * Jika terdapat lebih dari 1 file (dipisahkan koma/baris baru), mengembalikan semuanya berurutan.
     */
    public static function extractDriveFileEntries(string $cellValue): array {
        $cellValue = trim($cellValue);
        if ($cellValue === '') return [];

        // Pisahkan beberapa URL jika Google Form mengizinkan upload > 1 file
        $parts = preg_split('/[\s,;]+/', $cellValue) ?: [$cellValue];
        $entries = [];

        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') continue;

            $fileId = null;
            $docType = 'file';

            if (preg_match('/docs\.google\.com\/document\/d\/([a-zA-Z0-9_-]+)/i', $part, $m)) {
                $fileId = $m[1];
                $docType = 'document';
            } elseif (preg_match('/docs\.google\.com\/spreadsheets\/d\/([a-zA-Z0-9_-]+)/i', $part, $m)) {
                $fileId = $m[1];
                $docType = 'spreadsheet';
            } elseif (preg_match('/docs\.google\.com\/presentation\/d\/([a-zA-Z0-9_-]+)/i', $part, $m)) {
                $fileId = $m[1];
                $docType = 'presentation';
            } elseif (preg_match('/drive\.google\.com\/file\/d\/([a-zA-Z0-9_-]+)/i', $part, $m)) {
                $fileId = $m[1];
            } elseif (preg_match('/[?&]id=([a-zA-Z0-9_-]+)/i', $part, $m)) {
                $fileId = $m[1];
            } elseif (preg_match('/^[a-zA-Z0-9_-]{20,60}$/', $part)) {
                $fileId = $part;
            }

            if ($fileId) {
                $canonicalUrl = match ($docType) {
                    'document'     => "https://docs.google.com/document/d/{$fileId}/edit",
                    'spreadsheet'  => "https://docs.google.com/spreadsheets/d/{$fileId}/edit",
                    'presentation' => "https://docs.google.com/presentation/d/{$fileId}/edit",
                    default        => "https://drive.google.com/file/d/{$fileId}/view"
                };
                $entries[] = [
                    'fileId'  => $fileId,
                    'docType' => $docType,
                    'url'     => $canonicalUrl
                ];
            }
        }

        return $entries;
    }

    /**
     * Normalisasi nama untuk pencocokan fleksibel
     */
    private static function normalizeName(string $name): string {
        $lower = strtolower(trim($name));
        $clean = preg_replace('/[^a-z0-9\s]/', ' ', $lower) ?? $lower;
        return trim(preg_replace('/\s+/', ' ', $clean) ?? $clean);
    }

    /**
     * Mem-parsing CSV hasil Google Form / Google Sheets dan mencocokkan ke daftar mahasiswa kelas
     */
    public static function parseAndMatchCsv(string $csvContent, string $taskId, string $classId): array {
        $csvContent = preg_replace('/^\xEF\xBB\xBF/', '', $csvContent);
        $lines = preg_split("/\r\n|\n|\r/", trim($csvContent));
        $lines = array_values(array_filter($lines, fn($l) => trim($l) !== ''));

        if (count($lines) < 2) {
            throw new Exception('File CSV kosong atau tidak memiliki baris data (minimal harus ada baris header dan 1 baris data).');
        }

        $firstLine = $lines[0];
        $delimiter = (substr_count($firstLine, ';') > substr_count($firstLine, ',')) ? ';' : ',';

        $rows = [];
        foreach ($lines as $line) {
            $rows[] = str_getcsv($line, $delimiter);
        }

        $headers = array_map(fn($h) => strtolower(trim((string)$h)), $rows[0]);
        $nimCols = [];
        $nameCols = [];
        $fileCols = [];

        // 1. Deteksi semua kolom kandidat berdasarkan header Google Form (mendukung form bercabang per kelas)
        foreach ($headers as $idx => $h) {
            if (str_contains($h, 'nim') || str_contains($h, 'npm') || str_contains($h, 'nrp') || str_contains($h, 'nobp') || str_contains($h, 'id mahasiswa')) {
                $nimCols[] = $idx;
            }
            if (str_contains($h, 'nama') || str_contains($h, 'name')) {
                $nameCols[] = $idx;
            }
            if (
                str_contains($h, 'upload') ||
                str_contains($h, 'file') ||
                str_contains($h, 'berkas') ||
                str_contains($h, 'dokumen') ||
                str_contains($h, 'lampiran') ||
                str_contains($h, 'tugas') ||
                str_contains($h, 'jawaban') ||
                str_contains($h, 'drive') ||
                str_contains($h, 'link') ||
                str_contains($h, 'url') ||
                str_contains($h, 'tautan')
            ) {
                $fileCols[] = $idx;
            }
        }

        // 2. Fallback deteksi kolom file dari isi baris data pertama
        if (empty($fileCols)) {
            for ($r = 1; $r < min(count($rows), 10); $r++) {
                foreach ($rows[$r] as $idx => $val) {
                    if (!empty(self::extractDriveFileEntries((string)$val)) && !in_array($idx, $fileCols, true)) {
                        $fileCols[] = $idx;
                    }
                }
            }
        }

        if (empty($fileCols)) {
            throw new Exception('Kolom Upload File / Link Google Drive tidak ditemukan pada Google Sheet. Pastikan terdapat kolom berisi tautan Google Drive hasil upload Google Form.');
        }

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

        $matchedByNim = []; // Jika mahasiswa isi form > 1x, baris terakhir menimpa yang lama
        $unmatchedRows = [];
        $invalidUrlRows = [];

        for ($r = 1; $r < count($rows); $r++) {
            $row = $rows[$r];

            // Cari sel file Drive dari kolom file kandidat (atau fallback semua kolom di baris ini)
            $rawFileCell = '';
            $driveEntries = [];
            foreach ($fileCols as $fIdx) {
                $val = trim((string)($row[$fIdx] ?? ''));
                if ($val === '') continue;
                if ($rawFileCell === '') $rawFileCell = $val;
                $entries = self::extractDriveFileEntries($val);
                if (!empty($entries)) {
                    $rawFileCell = $val;
                    $driveEntries = $entries;
                    break;
                }
            }

            if ($rawFileCell === '' && empty($driveEntries)) {
                foreach ($row as $idx => $val) {
                    $val = trim((string)$val);
                    if ($val === '') continue;
                    $entries = self::extractDriveFileEntries($val);
                    if (!empty($entries)) {
                        $rawFileCell = $val;
                        $driveEntries = $entries;
                        break;
                    }
                }
            }

            if ($rawFileCell === '' && empty($driveEntries)) {
                continue;
            }

            // Kumpulkan nilai NIM & Nama non-kosong dari kolom kandidat untuk tampilan/pencocokan
            $rawNim = '';
            foreach ($nimCols as $nIdx) {
                $v = trim((string)($row[$nIdx] ?? ''));
                if ($v !== '') {
                    $rawNim = $v;
                    break;
                }
            }

            $rawNama = '';
            foreach ($nameCols as $nmIdx) {
                $v = trim((string)($row[$nmIdx] ?? ''));
                if ($v !== '') {
                    $rawNama = $v;
                    break;
                }
            }

            if (empty($driveEntries)) {
                $invalidUrlRows[] = [
                    'row'  => $r + 1,
                    'nama' => $rawNama,
                    'nim'  => $rawNim,
                    'url'  => $rawFileCell
                ];
                continue;
            }

            // Ambil file terakhir yang diupload apabila mahasiswa mengunggah > 1 file
            $selectedDrive = end($driveEntries);

            $matchedStudent = null;
            $matchedInputName = $rawNama;

            // Bangun daftar seluruh sel kandidat (prioritaskan kolom NIM/Nama, lalu semua kolom non-file & non-URL lainnya)
            $allCandidateCells = [];
            foreach (array_merge($nimCols, $nameCols) as $idx) {
                $v = trim((string)($row[$idx] ?? ''));
                if ($v !== '' && !in_array($idx, $fileCols, true)) {
                    $allCandidateCells[$idx] = $v;
                }
            }
            foreach ($row as $idx => $val) {
                if (isset($allCandidateCells[$idx]) || in_array($idx, $fileCols, true)) continue;
                $v = trim((string)$val);
                if ($v === '') continue;
                // Abaikan sel URL, email, atau timestamp murni
                if (str_contains($v, 'http://') || str_contains($v, 'https://') || filter_var($v, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }
                $allCandidateCells[$idx] = $v;
            }

            // Prioritas 1: Cocokkan via NIM di semua sel kandidat
            foreach ($allCandidateCells as $cellVal) {
                $lowerVal = strtolower($cellVal);
                $sanVal = preg_replace('/[^0-9a-z]/', '', $lowerVal);
                if (isset($studentByNim[$lowerVal])) {
                    $matchedStudent = $studentByNim[$lowerVal];
                    break;
                }
                if ($sanVal !== '' && isset($studentBySanitizedNim[$sanVal])) {
                    $matchedStudent = $studentBySanitizedNim[$sanVal];
                    break;
                }
            }

            // Prioritas 2: Cocokkan via Nama di semua sel kandidat (exact match dulu, lalu fuzzy match >= 80%)
            if ($matchedStudent === null) {
                $bestScore = 0.0;
                $bestStudent = null;
                $bestInput = $rawNama;

                foreach ($allCandidateCells as $cellVal) {
                    $normInput = self::normalizeName($cellVal);
                    if (strlen($normInput) < 3 || is_numeric(str_replace(' ', '', $normInput))) {
                        continue;
                    }

                    foreach ($students as $st) {
                        $normStudent = self::normalizeName($st['nama_mahasiswa']);
                        if ($normStudent === '') continue;

                        if ($normInput === $normStudent) {
                            $matchedStudent = $st;
                            $matchedInputName = $cellVal;
                            break 2;
                        }

                        similar_text($normInput, $normStudent, $pct);
                        if ($pct > $bestScore) {
                            $bestScore = $pct;
                            $bestStudent = $st;
                            $bestInput = $cellVal;
                        }
                    }
                }

                if ($matchedStudent === null && $bestStudent !== null && $bestScore >= 80.0) {
                    $matchedStudent = $bestStudent;
                    $matchedInputName = $bestInput;
                }
            }

            if ($matchedStudent) {
                $matchedByNim[$matchedStudent['nim']] = [
                    'nim'       => $matchedStudent['nim'],
                    'nama'      => $matchedStudent['nama_mahasiswa'],
                    'inputNama' => $matchedInputName,
                    'fileId'    => $selectedDrive['fileId'],
                    'docType'   => $selectedDrive['docType'],
                    'driveUrl'  => $selectedDrive['url']
                ];
            } else {
                if ($rawNama === '' && !empty($allCandidateCells)) {
                    // Ambil teks terpanjang non-tanggal sebagai label baris tidak cocok
                    foreach ($allCandidateCells as $cVal) {
                        if (!preg_match('/^\d{1,4}[\/-]\d{1,2}[\/-]\d{1,4}/', $cVal) && strlen($cVal) > strlen($rawNama)) {
                            $rawNama = $cVal;
                        }
                    }
                }
                $unmatchedRows[] = [
                    'row'      => $r + 1,
                    'nim'      => $rawNim,
                    'nama'     => $rawNama,
                    'fileId'   => $selectedDrive['fileId'],
                    'driveUrl' => $selectedDrive['url']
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

    /**
     * Mengunduh satu berkas Google Drive milik mahasiswa ke folder kelas dengan prefiks NIM
     */
    public static function downloadStudentDriveFile(
        string $taskId,
        string $classId,
        string $nim,
        string $fileId,
        string $driveUrl = '',
        ?string $userId = null
    ): array {
        $destDir = FileService::getSubmissionsDir($taskId, $classId);
        if (!is_dir($destDir)) {
            @mkdir($destDir, 0755, true);
        }

        $cleanNim = preg_replace('/[^a-zA-Z0-9_-]/', '', trim($nim));
        $token = GoogleDriveService::getValidAccessToken($userId);

        $originalName = "tugas_{$fileId}.pdf";
        $mimeType = '';
        $driveSize = null;
        $modifiedTime = null;
        $downloaded = false;
        $targetFileName = '';

        if ($token) {
            $meta = GoogleDriveService::getFileMetadata($fileId, $userId);
            if ($meta && !empty($meta['name'])) {
                $originalName = $meta['name'];
                $mimeType = $meta['mimeType'] ?? '';
                $driveSize = isset($meta['size']) ? (int)$meta['size'] : null;
                $modifiedTime = $meta['modifiedTime'] ?? null;
            }

            $cleanOrig = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $originalName);
            if ($mimeType === 'application/vnd.google-apps.document') {
                $cleanOrig = preg_replace('/\.docx?$/i', '', $cleanOrig) . '.pdf';
            } elseif ($mimeType === 'application/vnd.google-apps.spreadsheet') {
                $cleanOrig = preg_replace('/\.xlsx?$/i', '', $cleanOrig) . '.pdf';
            }

            // Pastikan nama file lokal memuat NIM mahasiswa agar tidak tertukar atau tertimpa
            if ($cleanNim !== '' && !str_starts_with(strtolower($cleanOrig), strtolower($cleanNim))) {
                $targetFileName = "{$cleanNim}_{$cleanOrig}";
            } else {
                $targetFileName = $cleanOrig;
            }

            $targetPath = "{$destDir}/{$targetFileName}";

            if (file_exists($targetPath) && filesize($targetPath) > 0 && ($driveSize === null || filesize($targetPath) === $driveSize)) {
                if (!empty($modifiedTime) && ($mtime = strtotime($modifiedTime)) > 0) {
                    @touch($targetPath, $mtime);
                }
                $downloaded = true;
            } else {
                $downloaded = GoogleDriveService::downloadFile($fileId, $targetPath, $mimeType, $userId);
                if ($downloaded && !empty($modifiedTime) && ($mtime = strtotime($modifiedTime)) > 0) {
                    @touch($targetPath, $mtime);
                }
            }
        } else {
            // Fallback unduh publik jika Google OAuth belum terhubung
            $targetFileName = ($cleanNim !== '' ? "{$cleanNim}_" : '') . "form_{$fileId}";
            $targetPath = "{$destDir}/{$targetFileName}";
            $publicRes = self::downloadPublicDriveFile($fileId, $targetPath);
            if ($publicRes['success']) {
                $downloaded = true;
                if (!empty($publicRes['fileName'])) {
                    $cleanOrig = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $publicRes['fileName']);
                    $finalName = ($cleanNim !== '' && !str_starts_with(strtolower($cleanOrig), strtolower($cleanNim)))
                        ? "{$cleanNim}_{$cleanOrig}"
                        : $cleanOrig;
                    $finalPath = "{$destDir}/{$finalName}";
                    if ($finalPath !== $targetPath && @rename($targetPath, $finalPath)) {
                        $targetFileName = $finalName;
                        $targetPath = $finalPath;
                    }
                }
            } else {
                return [
                    'success' => false,
                    'message' => $publicRes['message'] ?? 'Akun Google belum terhubung dan file bersifat privat. Hubungkan Google Drive di Pengaturan.'
                ];
            }
        }

        if (!$downloaded) {
            return [
                'success' => false,
                'message' => "Gagal mengunduh file Drive ({$fileId}). Pastikan akun Google Anda memiliki akses ke file hasil Google Form tersebut."
            ];
        }

        // Perbarui drive_files_map.json agar "Lihat Berkas" tetap mengarah ke Google Drive asli
        $canonicalUrl = $driveUrl !== '' ? $driveUrl : "https://drive.google.com/file/d/{$fileId}/view";
        $classMap = GoogleDriveService::getDriveFileMap($taskId, $classId);
        $classMap[$targetFileName] = [
            'fileId'       => $fileId,
            'name'         => $targetFileName,
            'driveUrl'     => $canonicalUrl,
            'mimeType'     => $mimeType,
            'modifiedTime' => $modifiedTime ?: date('c'),
            'source'       => 'google_form_sheet'
        ];
        GoogleDriveService::saveDriveFileMap($taskId, $classId, $classMap);

        return [
            'success'  => true,
            'fileName' => $targetFileName,
            'fileId'   => $fileId,
            'driveUrl' => $canonicalUrl
        ];
    }

    /**
     * Fallback pengunduhan publik Google Drive apabila OAuth tidak tersedia
     */
    private static function downloadPublicDriveFile(string $fileId, string $targetPath): array {
        $url = "https://drive.google.com/uc?export=download&id=" . urlencode($fileId);
        $ch = curl_init($url);
        $responseHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HEADERFUNCTION => function ($curl, $header) use (&$responseHeaders) {
                $len = strlen($header);
                $parts = explode(':', $header, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $len;
            }
        ]);

        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code < 200 || $code >= 300 || empty($body)) {
            return [
                'success' => false,
                'message' => 'Gagal mengakses file Drive secara publik. Hubungkan akun Google di Pengaturan agar sistem dapat mengunduh file Google Form.'
            ];
        }

        $headSample = strtolower(substr((string)$body, 0, 500));
        if (str_contains($headSample, '<html') || str_contains($headSample, '<!doctype html')) {
            return [
                'success' => false,
                'message' => 'File Google Form bersifat privat. Silakan hubungkan akun Google Drive Anda di Pengaturan terlebih dahulu.'
            ];
        }

        $fileName = '';
        if (!empty($responseHeaders['content-disposition']) && preg_match('/filename\*?=(?:UTF-8\'\')?["\']?([^"\';\r\n]+)["\']?/i', $responseHeaders['content-disposition'], $m)) {
            $fileName = urldecode(trim($m[1]));
        }

        if (@file_put_contents($targetPath, $body) === false) {
            return ['success' => false, 'message' => 'Gagal menyimpan file ke direktori server.'];
        }

        return [
            'success'  => true,
            'fileName' => $fileName
        ];
    }

    /**
     * Memproses impor penuh dari CSV/Google Sheet: cocokkan mahasiswa dan unduh seluruh berkas ke server
     */
    public static function importFromSheet(
        string $taskId,
        string $classId,
        string $csvContent,
        ?string $userId = null,
        ?string $sheetUrl = null
    ): array {
        @set_time_limit(240);
        @ini_set('memory_limit', '256M');

        if (!empty($sheetUrl)) {
            self::saveSheetUrl($taskId, $classId, $sheetUrl);
        }

        $parsed = self::parseAndMatchCsv($csvContent, $taskId, $classId);
        $downloaded = [];
        $downloadErrors = [];

        foreach ($parsed['matched'] as $entry) {
            $res = self::downloadStudentDriveFile(
                $taskId,
                $classId,
                $entry['nim'],
                $entry['fileId'],
                $entry['driveUrl'],
                $userId
            );
            if ($res['success']) {
                $downloaded[] = [
                    'nim'      => $entry['nim'],
                    'nama'     => $entry['nama'],
                    'fileName' => $res['fileName'],
                    'driveUrl' => $res['driveUrl']
                ];
            } else {
                $downloadErrors[] = [
                    'nim'     => $entry['nim'],
                    'nama'    => $entry['nama'],
                    'fileId'  => $entry['fileId'],
                    'message' => $res['message']
                ];
            }
        }

        $submissionsDir = FileService::getSubmissionsDir($taskId, $classId);
        $submissionFiles = is_dir($submissionsDir)
            ? array_values(array_diff(scandir($submissionsDir), ['.', '..', 'drive_files_map.json']))
            : [];

        return [
            'success'         => true,
            'downloadedCount' => count($downloaded),
            'downloaded'      => $downloaded,
            'matchedCount'    => count($parsed['matched']),
            'unmatched'       => $parsed['unmatched'],
            'invalidUrls'     => $parsed['invalidUrls'],
            'downloadErrors'  => $downloadErrors,
            'uploadedCount'   => count($submissionFiles),
            'savedSheetUrl'   => !empty($sheetUrl) ? $sheetUrl : self::getSavedSheetUrl($taskId, $classId),
            'message'         => "Berhasil mengunduh " . count($downloaded) . " berkas mahasiswa dari Google Sheet ke server."
        ];
    }
}
