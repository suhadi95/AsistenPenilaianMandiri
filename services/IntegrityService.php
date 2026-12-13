<?php
/**
 * @fileoverview Layanan Deteksi Integritas Akademik:
 * 1. Deteksi Jawaban Copy-Paste Antar Mahasiswa (Plagiarisme & Kesamaan Teks)
 * 2. Deteksi Residu Percakapan Chatbot AI yang Lupa Dihapus Mahasiswa
 */

require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Helper.php';
require_once __DIR__ . '/FileService.php';

class IntegrityService {
    /**
     * Ekstraksi teks dari berkas PDF murni PHP tanpa ketergantungan library eksternal
     */
    /**
     * Ekstraksi teks dari berkas PDF murni PHP tanpa ketergantungan library eksternal
     * Mendukung dekompresi FlateDecode dan translasi ToUnicode CMap (CIDFont/Identity-H)
     */
    public static function extractTextFromPdf(string $filePath): string {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            return '';
        }

        $content = @file_get_contents($filePath);
        if (!$content) {
            return '';
        }

        // 1. Kumpulkan seluruh objek PDF (ISO 32000-1)
        $objects = [];
        if (preg_match_all('#(\d+)\s+(\d+)\s+obj\b([\s\S]*?)\bendobj\b#', $content, $rawObjs, PREG_SET_ORDER)) {
            foreach ($rawObjs as $ro) {
                $objects[(int)$ro[1]] = $ro[3];
            }
        }

        // 2. Ekstraksi dan parsing seluruh ToUnicode CMap stream
        $cmaps = [];
        foreach ($objects as $num => $body) {
            if (!preg_match('#stream[\r\n]+([\s\S]*?)[\r\n]+endstream#', $body, $sm)) {
                continue;
            }
            $decomp = self::decompressPdfStream($sm[1]);
            if ($decomp && strpos($decomp, 'begincmap') !== false) {
                $cmaps[$num] = self::parseCMapStream($decomp);
            }
        }

        // 3. Petakan font dan font name ke CMap
        $fontObjToCMap = [];
        foreach ($objects as $num => $body) {
            if (preg_match('#/Type\s*/Font\b#', $body) && preg_match('#/ToUnicode\s+(\d+)\s+\d+\s+R#', $body, $tum)) {
                $tuNum = (int)$tum[1];
                if (isset($cmaps[$tuNum])) {
                    $fontObjToCMap[$num] = $cmaps[$tuNum];
                }
            }
        }

        $fontNameToCMap = [];
        foreach ($objects as $num => $body) {
            if (preg_match('#/Font\s*<<([\s\S]*?)>>#', $body, $fm)) {
                if (preg_match_all('#/([A-Za-z0-9_\-]+)\s+(\d+)\s+\d+\s+R#', $fm[1], $frs, PREG_SET_ORDER)) {
                    foreach ($frs as $fr) {
                        $fName = $fr[1];
                        $fObj = (int)$fr[2];
                        if (isset($fontObjToCMap[$fObj])) {
                            $fontNameToCMap[$fName] = $fontObjToCMap[$fObj];
                        }
                    }
                }
            }
        }

        // CMap gabungan sebagai fallback jika font name tidak terdeteksi (dibatasi agar hemat memori)
        $mergedCMap = [];
        foreach ($cmaps as $cm) {
            foreach ($cm as $cid => $char) {
                if (count($mergedCMap) >= 30000) break 2;
                $mergedCMap[$cid] = $char;
            }
        }

        $textResult = '';

        // 4. Ekstraksi teks dari content streams
        foreach ($objects as $num => $body) {
            // Lewati stream biner non-konten (Font file, image, XRef, Metadata, dll)
            if (preg_match('#/(?:FontFile[123]?|Type\s*/\s*Font\b|Subtype\s*/\s*(?:Image|Type1C|TrueType|CIDFontType[02]|ICCBased)|Type\s*/\s*(?:XRef|Metadata|ObjStm))#i', $body)) {
                continue;
            }

            if (!preg_match('#stream[\r\n]+([\s\S]*?)[\r\n]+endstream#', $body, $sm)) {
                continue;
            }

            $decomp = self::decompressPdfStream($sm[1]);
            if (!$decomp || strpos($decomp, 'BT') === false) {
                continue;
            }

            // Ekstraksi teks HANYA dari blok BT ... ET
            if (preg_match_all('#\bBT\b([\s\S]*?)\bET\b#s', $decomp, $btBlocks)) {
                foreach ($btBlocks[1] as $bt) {
                    $currentFontMap = $mergedCMap;
                    if (preg_match('#/([A-Za-z0-9_\-]+)\s+[\d\.]+\s+Tf#', $bt, $tfm)) {
                        $fName = $tfm[1];
                        if (isset($fontNameToCMap[$fName])) {
                            $currentFontMap = $fontNameToCMap[$fName];
                        }
                    }

                    // TJ array: [(teks1) 10 <hex2>] TJ
                    if (preg_match_all('#\[(.*?)\]\s*TJ#s', $bt, $tjArr)) {
                        foreach ($tjArr[1] as $block) {
                            if (preg_match_all('#<([0-9a-fA-F]+)>#', $block, $hexMatches)) {
                                foreach ($hexMatches[1] as $h) {
                                    $textResult .= self::decodeHexPdfStringWithCMap($h, $currentFontMap, $mergedCMap);
                                }
                            }
                            if (preg_match_all('#\((.*?)\)#s', $block, $litMatches)) {
                                foreach ($litMatches[1] as $lit) {
                                    $textResult .= self::decodePdfString($lit);
                                }
                            }
                        }
                        $textResult .= ' ';
                    }

                    // <hex> Tj
                    if (preg_match_all('#<([0-9a-fA-F]+)>\s*Tj#', $bt, $hexTj)) {
                        foreach ($hexTj[1] as $h) {
                            $textResult .= self::decodeHexPdfStringWithCMap($h, $currentFontMap, $mergedCMap);
                        }
                        $textResult .= ' ';
                    }

                    // (text) Tj
                    if (preg_match_all('#\((.*?)\)\s*Tj#s', $bt, $litTj)) {
                        foreach ($litTj[1] as $lit) {
                            $textResult .= self::decodePdfString($lit) . ' ';
                        }
                    }

                    // Operator ' dan "
                    if (preg_match_all('#\((.*?)\)\s*[\'"]#s', $bt, $quoteMatches)) {
                        foreach ($quoteMatches[1] as $qm) {
                            $textResult .= self::decodePdfString($qm) . ' ';
                        }
                    }
                }
            }
        }

        // Fallback jika tidak ada objek yang berhasil diekstrak
        if (empty(trim($textResult)) && preg_match_all('#stream[\r\n]+([\s\S]*?)[\r\n]+endstream#', $content, $allStreams)) {
            foreach ($allStreams[1] as $streamData) {
                $decomp = self::decompressPdfStream($streamData);
                if (!$decomp || strpos($decomp, 'BT') === false) continue;
                if (preg_match_all('#\bBT\b([\s\S]*?)\bET\b#s', $decomp, $btBlocks)) {
                    foreach ($btBlocks[1] as $bt) {
                        if (preg_match_all('#\((.*?)\)\s*Tj#s', $bt, $tjMatches)) {
                            foreach ($tjMatches[1] as $tm) {
                                $textResult .= ' ' . self::decodePdfString($tm);
                            }
                        }
                    }
                }
            }
        }

        // Bersihkan kontrol karakter non-printable (null bytes, form feed, dsb)
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', ' ', $textResult);
        // Normalisasi spasi dan baris serta validasi encoding UTF-8
        $cleaned = preg_replace('/[ \t]+/', ' ', $cleaned);
        $cleaned = preg_replace('/[\r\n]+/', "\n", $cleaned);
        $finalText = trim(mb_convert_encoding($cleaned, 'UTF-8', 'UTF-8'));

        if (self::isGibberish($finalText)) {
            return '';
        }

        return $finalText;
    }

    /**
     * Dekompresi stream PDF dengan penanganan zlib/gzuncompress/gzinflate
     */
    private static function decompressPdfStream(string $streamData): string {
        $uncompressed = '';
        if (function_exists('gzuncompress')) {
            $uncompressed = @gzuncompress($streamData);
        }
        if (!$uncompressed && function_exists('gzinflate')) {
            $uncompressed = @gzinflate($streamData);
            if (!$uncompressed && strlen($streamData) > 2) {
                $uncompressed = @gzinflate(substr($streamData, 2));
            }
        }
        return $uncompressed ?: '';
    }

    /**
     * Parsing ToUnicode CMap (ISO 32000-1) untuk menerjemahkan glyph/CID ke karakter UTF-8 asli
     */
    private static function parseCMapStream(string $cmapText): array {
        $mapping = [];
        if (preg_match_all('#\d+\s+beginbfchar([\s\S]*?)endbfchar#', $cmapText, $charBlocks)) {
            foreach ($charBlocks[1] as $block) {
                if (preg_match_all('#<([0-9a-fA-F]+)>\s*<([0-9a-fA-F]+)>#', $block, $entries, PREG_SET_ORDER)) {
                    foreach ($entries as $e) {
                        if (count($mapping) >= 20000) break 2;
                        $src = hexdec($e[1]);
                        $dst = hexdec($e[2]);
                        if ($dst > 0 && $dst <= 0x10FFFF) {
                            $ch = mb_chr($dst, 'UTF-8');
                            if ($ch !== false) {
                                $mapping[$src] = $ch;
                            }
                        }
                    }
                }
            }
        }
        if (preg_match_all('#\d+\s+beginbfrange([\s\S]*?)endbfrange#', $cmapText, $rangeBlocks)) {
            foreach ($rangeBlocks[1] as $block) {
                if (preg_match_all('#<([0-9a-fA-F]+)>\s*<([0-9a-fA-F]+)>\s*<([0-9a-fA-F]+)>#', $block, $seqRanges, PREG_SET_ORDER)) {
                    foreach ($seqRanges as $sr) {
                        if (count($mapping) >= 20000) break 2;
                        $start = hexdec($sr[1]);
                        $end = hexdec($sr[2]);
                        $destStart = hexdec($sr[3]);
                        // Batasi rentang agar CMap besar/identity (mis. <0000> <FFFFFF>) tidak menghabiskan memori PHP
                        if ($end < $start || ($end - $start) > 4096) {
                            continue;
                        }
                        for ($c = $start; $c <= $end; $c++) {
                            if (count($mapping) >= 20000) break 3;
                            $codePoint = $destStart + ($c - $start);
                            if ($codePoint > 0 && $codePoint <= 0x10FFFF) {
                                $ch = mb_chr($codePoint, 'UTF-8');
                                if ($ch !== false) {
                                    $mapping[$c] = $ch;
                                }
                            }
                        }
                    }
                }
            }
        }
        return $mapping;
    }

    /**
     * Decode string heksadesimal dalam PDF menggunakan ToUnicode CMap jika tersedia (CIDFont / Type0)
     */
    private static function decodeHexPdfStringWithCMap(string $hex, array $fontMap, array $fallbackMap): string {
        $clean = preg_replace('/[^0-9a-fA-F]/', '', $hex);
        if (empty($clean)) return '';

        $len = strlen($clean);
        // Type0 / 2-byte CID: setiap 4 hex digit adalah 1 karakter CID
        if ($len % 4 === 0 && (!empty($fontMap) || !empty($fallbackMap))) {
            $result = '';
            for ($i = 0; $i < $len; $i += 4) {
                $cid = hexdec(substr($clean, $i, 4));
                if (isset($fontMap[$cid])) {
                    $result .= $fontMap[$cid];
                } elseif (isset($fallbackMap[$cid])) {
                    $result .= $fallbackMap[$cid];
                } else {
                    $result .= ' ';
                }
            }
            return $result;
        }

        // Fallback 1-byte hex string standar
        return self::decodeHexPdfString($hex);
    }

    /**
     * Decode string heksadesimal dalam PDF (e.g. <48656c6c6f> -> Hello)
     */
    private static function decodeHexPdfString(string $hex): string {
        $cleanHex = preg_replace('/[^0-9a-fA-F]/', '', $hex);
        if (strlen($cleanHex) % 2 !== 0) {
            $cleanHex .= '0';
        }
        $bin = @hex2bin($cleanHex);
        if (!$bin) return '';

        // Deteksi UTF-16BE BOM (\xFE\xFF)
        if (str_starts_with($bin, "\xFE\xFF")) {
            return mb_convert_encoding(substr($bin, 2), 'UTF-8', 'UTF-16BE');
        }
        // Deteksi 2-byte ASCII (\x00A\x00B)
        if (strlen($bin) >= 4 && substr($bin, 0, 1) === "\x00" && substr($bin, 2, 1) === "\x00") {
            return @mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE') ?: '';
        }
        return mb_check_encoding($bin, 'UTF-8') ? $bin : utf8_encode($bin);
    }

    /**
     * Menghitung hash dari seluruh aliran konten/gambar di dalam PDF (untuk mendeteksi duplikasi gambar/diagram)
     */
    public static function getPdfStreamsHash(string $filePath): string {
        if (!file_exists($filePath) || !is_readable($filePath)) return '';
        $content = @file_get_contents($filePath);
        if (!$content) return '';

        // Tangkap seluruh blok stream ... endstream
        if (preg_match_all('#stream[\r\n]+([\s\S]*?)[\r\n]+endstream#', $content, $matches)) {
            if (!empty($matches[1])) {
                return sha1(implode('|', $matches[1]));
            }
        }
        return '';
    }

    /**
     * Mengambil sidik jari gabungan seluruh berkas media/gambar di dalam berkas Word (.docx)
     */
    public static function getDocxMediaHash(string $filePath): string {
        if (!class_exists('ZipArchive') || !file_exists($filePath) || !is_readable($filePath)) {
            return '';
        }
        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            return '';
        }
        $hashes = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_starts_with($name, 'word/media/')) {
                $bytes = $zip->getFromIndex($i);
                if ($bytes && strlen($bytes) > 100) {
                    $hashes[] = sha1($bytes);
                }
            }
        }
        $zip->close();
        if (empty($hashes)) return '';
        sort($hashes);
        return sha1(implode('|', $hashes));
    }

    /**
     * Memeriksa apakah teks yang diekstrak merupakan sampah karakter biner / font terenkripsi / deretan angka koordinat (bukan teks bacaan alami)
     */
    public static function isGibberish(string $text): bool {
        $trimmed = trim($text);
        if (strlen($trimmed) < 20) return false;

        // Normalisasi encoding UTF-8 agar fungsi pemrosesan teks tidak gagal
        $validUtf8 = mb_convert_encoding($trimmed, 'UTF-8', 'UTF-8');
        $tokens = preg_split('/\s+/', $validUtf8);
        if (!is_array($tokens)) return true;

        $total = count($tokens);
        if ($total < 10) return false;

        $singleLetters = 0;
        $vowelDeficient = 0;
        $numberTokens = 0;
        foreach ($tokens as $t) {
            $len = mb_strlen($t);
            if (is_numeric($t)) {
                $numberTokens++;
            }
            if ($len === 1) {
                $singleLetters++;
            } elseif ($len >= 6 && !preg_match('/[aiueo]/i', $t)) {
                $vowelDeficient++;
            }
        }

        // Teks dianggap sampah artefak jika didominasi angka murni (>35%), huruf tunggal (>30%), atau kata tanpa vokal (>25%)
        if (($numberTokens / $total) > 0.35 || ($singleLetters / $total) > 0.30 || ($vowelDeficient / $total) > 0.25) {
            return true;
        }

        $ratio = ($singleLetters + $vowelDeficient + $numberTokens) / $total;
        return $ratio > 0.45;
    }

    /**
     * Decode karakter escape dalam string PDF
     */
    private static function decodePdfString(string $str): string {
        // Octal escape sequences \123
        $str = preg_replace_callback('/\\\\([0-7]{1,3})/', function ($m) {
            return chr(octdec($m[1]));
        }, $str);

        // Standard escapes
        $replace = [
            '\\n'  => "\n",
            '\\r'  => "\r",
            '\\t'  => "\t",
            '\\b'  => "\b",
            '\\f'  => "\f",
            '\\('  => '(',
            '\\)'  => ')',
            '\\\\' => '\\'
        ];
        return strtr($str, $replace);
    }

    /**
     * Ekstraksi teks universal dari berbagai format berkas tugas mahasiswa
     */
    public static function extractTextFromFile(string $filePath): string {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            return '';
        }

        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

        // Format Word (.docx)
        if ($ext === 'docx') {
            return FileService::extractTextFromDocx($filePath);
        }

        // Format PDF
        if ($ext === 'pdf') {
            return self::extractTextFromPdf($filePath);
        }

        // Format Teks Murni, Markdown, Berkas Kode Program
        $textExts = ['txt', 'py', 'js', 'html', 'css', 'java', 'cpp', 'c', 'cs', 'php', 'json', 'csv', 'md', 'sql', 'rb', 'go', 'rs', 'kt', 'swift'];
        if (in_array($ext, $textExts, true)) {
            $raw = @file_get_contents($filePath);
            return $raw ? trim($raw) : '';
        }

        return '';
    }

    /**
     * Kamus Pola Deteksi Residu Chatbot AI
     * Menangkap sisa percakapan bot yang tertinggal karena mahasiswa teledor lupa menghapus.
     */
    private static function getAiBotPatterns(): array {
        return [
            // Kategori: Pertanyaan Penutup Bot (Sangat Khas & Pembuktian Mutlak)
            [
                'category'    => 'Pertanyaan Penutup Bot AI',
                'description' => 'Kalimat khas chatbot di akhir jawaban untuk menanyakan kecukupan hasil',
                'regex'       => '/\b(?:apakah|apa)\s+(?:jawaban|penjelasan|informasi|solusi|uraian|rangkuman|kode)\s+ini\s+sudah\s+(?:cukup|jelas|sesuai|lengkap|memuaskan)\b[\s\?]/iu',
                'label'       => 'apakah jawaban ini sudah cukup?'
            ],
            [
                'category'    => 'Tawaran Bantuan Tambahan Bot AI',
                'description' => 'Tawaran lanjutan chatbot yang tertinggal di akhir teks',
                'regex'       => '/\bapakah\s+ada\s+(?:hal|pertanyaan|bagian|poin)\s+lain\s+yang\s+(?:bisa|dapat)\s+saya\s+(?:bantu|jelaskan|tambahkan)\b[\s\?]/iu',
                'label'       => 'apakah ada hal lain yang bisa saya bantu?'
            ],
            [
                'category'    => 'Tawaran Bantuan Tambahan Bot AI',
                'description' => 'Pertanyaan chatbot mengenai hal yang ingin ditanyakan lagi',
                'regex'       => '/\b(?:ada|apakah\s+ada)\s+yang\s+ingin\s+(?:anda|kamu|saudara)\s+tanyakan\s+(?:lagi|kembali)\b[\s\?]/iu',
                'label'       => 'ada yang ingin ditanyakan lagi?'
            ],
            [
                'category'    => 'Salam Penutup Percakapan Bot AI',
                'description' => 'Penutup khas bot yang lupa dihapus',
                'regex'       => '/\bsemoga\s+(?:jawaban|penjelasan|informasi|solusi|kode|rangkuman)\s+ini\s+(?:dapat\s+)?(?:membantu|bermanfaat)\b/iu',
                'label'       => 'semoga jawaban ini membantu'
            ],
            [
                'category'    => 'Undangan Bertanya Bot AI',
                'description' => 'Ajakan bertanya khas chatbot asisten',
                'regex'       => '/\bjangan\s+ragu\s+untuk\s+(?:bertanya|menanyakan)\s+(?:lagi|kembali|lebih\s+lanjut)\b/iu',
                'label'       => 'jangan ragu untuk bertanya lagi'
            ],
            [
                'category'    => 'Instruksi Konfirmasi Bot AI',
                'description' => 'Instruksi khas bot untuk memberi tahu jika ada yang kurang jelas',
                'regex'       => '/\bsilakan\s+(?:beri\s+tahu|tanyakan|kabari)\s+(?:saya\s+)?jika\s+(?:ada\s+yang\s+)?(?:kurang\s+jelas|perlu\s+diperbaiki|perlu\s+ditambahkan)\b/iu',
                'label'       => 'silakan beri tahu jika ada yang kurang jelas'
            ],

            // Kategori: Kalimat Pembuka & Penegasan Bot AI
            [
                'category'    => 'Kalimat Pembuka Percakapan Bot AI',
                'description' => 'Afirmasi pembuka chatbot menjawab perintah',
                'regex'       => '/\btentu(?:saja)?[,!]?\s+(?:berikut|di\s+bawah\s+ini|ini\s+adalah)\s+(?:penjelasan|jawaban|rangkuman|kode|solusi|analisis|uraian)\b/iu',
                'label'       => 'tentu, berikut adalah jawaban...'
            ],
            [
                'category'    => 'Kalimat Pembuka Percakapan Bot AI',
                'description' => 'Pernyataan kesiapan chatbot membantu tugas',
                'regex'       => '/\bbaik[,!]?\s+saya\s+(?:akan\s+)?(?:bantu|membantu\s+anda)\s+(?:menjawab|menganalisis|menyelesaikan|membuatkan)\b/iu',
                'label'       => 'baik, saya akan membantu Anda menjawab...'
            ],
            [
                'category'    => 'Identifikasi Diri Sebagai AI',
                'description' => 'Bot secara eksplisit menyebut dirinya sebagai model AI/asisten',
                'regex'       => '/\bsebagai\s+(?:model\s+bahasa\s+)?(?:ai|kecerdasan\s+buatan|asisten\s+(?:virtual|ai))\b/iu',
                'label'       => 'sebagai model AI / asisten AI'
            ],

            // Kategori: Bahasa Inggris (English Bot Leftovers)
            [
                'category'    => 'Pertanyaan Penutup Bot (English)',
                'description' => 'English chatbot closing question',
                'regex'       => '/\b(?:does\s+this|did\s+this)\s+(?:answer|help\s+with)\s+your\s+question\b[\s\?]/iu',
                'label'       => 'does this answer your question?'
            ],
            [
                'category'    => 'Pertanyaan Penutup Bot (English)',
                'description' => 'English chatbot follow-up inquiry',
                'regex'       => '/\bis\s+there\s+anything\s+else\s+(?:i\s+can|i\s+could)\s+(?:help|assist)\s+(?:you\s+)?with\b[\s\?]/iu',
                'label'       => 'is there anything else I can help with?'
            ],
            [
                'category'    => 'Salam Penutup Bot (English)',
                'description' => 'English chatbot closing remark',
                'regex'       => '/\bhope\s+this\s+helps[!.]?/iu',
                'label'       => 'hope this helps!'
            ],
            [
                'category'    => 'Undangan Bertanya Bot (English)',
                'description' => 'English chatbot invitation to follow up',
                'regex'       => '/\b(?:feel\s+free\s+to\s+ask|let\s+me\s+know)\s+if\s+you\s+(?:have|need)\s+(?:any\s+)?(?:further|more|other)\s+(?:questions|help|clarification)\b/iu',
                'label'       => 'feel free to ask if you have further questions'
            ],
            [
                'category'    => 'Pembuka Bot (English)',
                'description' => 'English chatbot opening affirmation',
                'regex'       => '/\b(?:certainly|sure)[,!]?\s+(?:here\s+is|here\s+are|here\'s)\s+(?:the\s+)?(?:solution|code|answer|explanation)\b/iu',
                'label'       => 'certainly, here is the answer'
            ],
            [
                'category'    => 'Identifikasi Diri Sebagai AI (English)',
                'description' => 'Self-identification as AI model in English',
                'regex'       => '/\bas\s+an\s+ai(?:\s+language)?\s+model\b/iu',
                'label'       => 'as an AI language model'
            ],

            // Kategori: Artefak Antarmuka Chat & Reasoning Model
            [
                'category'    => 'Artefak Antarmuka Chatbot',
                'description' => 'Tombol / label antarmuka web ChatGPT/Claude yang tersalin',
                'regex'       => '/\b(?:regenerate\s+response|continue\s+generating|copy\s+code|edit\s+prompt)\b/iu',
                'label'       => 'artefak UI (regenerate response / copy code)'
            ],
            [
                'category'    => 'Artefak Model Penalaran (Reasoning Artifact)',
                'description' => 'Jejak penalaran model o1 / DeepSeek-R1 yang tersalin',
                'regex'       => '/\b(?:thinking\s+process|thought\s+for\s+\d+\s+seconds)\b/iu',
                'label'       => 'artefak penalaran (thought for X seconds)'
            ],

            // Kategori: Placeholder AI yang Lupa Diganti Mahasiswa
            [
                'category'    => 'Placeholder AI Belum Diganti',
                'description' => 'Format isian nama/NIM dari template AI yang tidak diisi mahasiswa',
                'regex'       => '/\[\s*(?:masukkan|ganti\s+dengan|isi\s+dengan)\s+(?:nama|nim|npm|identitas|data)\s*(?:anda|kamu)?\s*\]/iu',
                'label'       => '[masukkan nama/NIM Anda]'
            ]
        ];
    }

    /**
     * Memindai teks berkas mahasiswa untuk mendeteksi residu chatbot AI
     */
    public static function detectAiBotResidue(string $text): array {
        $trimmed = trim($text);
        if (empty($trimmed) || strlen($trimmed) < 20) {
            return [
                'detected'   => false,
                'matchCount' => 0,
                'matches'    => [],
                'summary'    => 'Teks kosong atau terlalu pendek.'
            ];
        }

        $patterns = self::getAiBotPatterns();
        $validUtf8 = mb_convert_encoding($trimmed, 'UTF-8', 'UTF-8');
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $validUtf8));
        if (!is_array($lines)) $lines = [];
        $totalLines = count($lines);

        $matchesFound = [];

        foreach ($patterns as $pat) {
            if (preg_match($pat['regex'], $trimmed, $globalMatch, PREG_OFFSET_CAPTURE)) {
                $matchedText = $globalMatch[0][0];
                $matchedOffset = $globalMatch[0][1];

                // Temukan nomor baris dan konteks kalimat sekitar
                $charCount = 0;
                $targetLineIndex = 0;
                foreach ($lines as $idx => $line) {
                    $charCount += strlen($line) + 1;
                    if ($charCount >= $matchedOffset) {
                        $targetLineIndex = $idx;
                        break;
                    }
                }

                // Ambil konteks: 1 baris sebelum dan 1 baris sesudah
                $startLine = max(0, $targetLineIndex - 1);
                $endLine = min($totalLines - 1, $targetLineIndex + 1);
                $contextLines = [];
                for ($li = $startLine; $li <= $endLine; $li++) {
                    $prefix = ($li === $targetLineIndex) ? '> ' : '   ';
                    $contextLines[] = $prefix . trim($lines[$li]);
                }
                $snippet = implode("\n", array_filter($contextLines));

                $matchesFound[] = [
                    'category'    => $pat['category'],
                    'label'       => $pat['label'],
                    'matchedText' => trim($matchedText),
                    'lineNumber'  => $targetLineIndex + 1,
                    'snippet'     => $snippet
                ];
            }
        }

        $detected = !empty($matchesFound);
        $summary = '';
        if ($detected) {
            $uniqueLabels = array_unique(array_map(fn($m) => "\"{$m['matchedText']}\"", $matchesFound));
            $summary = "Terdeteksi " . count($matchesFound) . " residu bot AI: " . implode(', ', array_slice($uniqueLabels, 0, 2));
        } else {
            $summary = 'Bersih (Tidak ditemukan residu percakapan chatbot AI).';
        }

        return [
            'detected'   => $detected,
            'matchCount' => count($matchesFound),
            'matches'    => $matchesFound,
            'summary'    => $summary
        ];
    }

    /**
     * Menghitung kemiripan teks antar dua dokumen menggunakan Word Shingling & Jaccard/Dice Index
     * Mendukung filter shingle template soal / petunjuk tugas agar hanya membandingkan teks jawaban murni mahasiswa
     */
    public static function calculateSimilarity(string $textA, string $textB, int $k = 4, array $templateShingles = []): array {
        $cleanA = self::tokenizeAndFilter($textA);
        $cleanB = self::tokenizeAndFilter($textB);

        $lenA = count($cleanA);
        $lenB = count($cleanB);

        // Jika salah satu dokumen terlalu pendek (< 3 kata bermakna)
        if ($lenA < 3 || $lenB < 3) {
            return [
                'percentage'      => 0.0,
                'jaccard'         => 0.0,
                'containmentA'    => 0.0,
                'containmentB'    => 0.0,
                'matchingPhrases' => []
            ];
        }

        // Cek jika salah satu teks adalah sampah biner/font PDF khusus
        if (self::isGibberish($textA) || self::isGibberish($textB)) {
            return [
                'percentage'      => 0.0,
                'jaccard'         => 0.0,
                'containmentA'    => 0.0,
                'containmentB'    => 0.0,
                'matchingPhrases' => [],
                'isGibberish'     => true,
                'note'            => 'Teks berkas terdeteksi sebagai artefak biner/font PDF khusus dan diabaikan dari pemindaian plagiasi teks.'
            ];
        }

        // Buat shingles k-gram
        $rawShinglesA = self::createShingles($cleanA, $k);
        $rawShinglesB = self::createShingles($cleanB, $k);

        // Filter shingle: buang seluruh shingle yang berasal dari template soal / instruksi penugasan
        $shinglesA = [];
        foreach ($rawShinglesA as $sh) {
            if (empty($templateShingles) || !isset($templateShingles[$sh])) {
                $shinglesA[] = $sh;
            }
        }
        $shinglesB = [];
        foreach ($rawShinglesB as $sh) {
            if (empty($templateShingles) || !isset($templateShingles[$sh])) {
                $shinglesB[] = $sh;
            }
        }

        $setA = array_unique($shinglesA);
        $setB = array_unique($shinglesB);
        $countA = count($setA);
        $countB = count($setB);

        // Jika setelah template soal dibuang tidak ada sisa teks jawaban unik
        if ($countA === 0 || $countB === 0) {
            return [
                'percentage'      => 0.0,
                'jaccard'         => 0.0,
                'containmentA'    => 0.0,
                'containmentB'    => 0.0,
                'matchingPhrases' => []
            ];
        }

        // Ambang batas volume minimal: Teks jawaban unik harus memiliki minimal 10 shingle (~35 kata bermakna)
        // Dokumen dengan sisa kata sangat sedikit (< 10 shingle) tidak valid untuk didakwa plagiasi
        if ($countA < 10 || $countB < 10) {
            return [
                'percentage'      => 0.0,
                'jaccard'         => 0.0,
                'containmentA'    => 0.0,
                'containmentB'    => 0.0,
                'matchingPhrases' => [],
                'note'            => 'Teks jawaban unik terlalu pendek untuk dianalisis plagiasi.'
            ];
        }

        // Jika kedua teks jawaban murni identik persis
        if ($setA === $setB) {
            $matchingPhrases = self::findMatchingPhrases($cleanA, $cleanB, 4, $templateShingles);
            return [
                'percentage'      => 100.0,
                'jaccard'         => 100.0,
                'containmentA'    => 100.0,
                'containmentB'    => 100.0,
                'matchingPhrases' => !empty($matchingPhrases) ? array_slice($matchingPhrases, 0, 5) : [
                    [
                        'wordCount' => $lenA,
                        'phrase'    => implode(' ', array_slice($cleanA, 0, 50))
                    ]
                ]
            ];
        }

        // Hitung irisan (Intersection) hanya pada teks jawaban unik mahasiswa
        $intersection = 0;
        $setBFlip = array_flip($setB);
        foreach ($setA as $shingle) {
            if (isset($setBFlip[$shingle])) {
                $intersection++;
            }
        }

        $union = $countA + $countB - $intersection;
        $jaccard = $union > 0 ? ($intersection / $union) : 0.0;
        $dice = ($countA + $countB) > 0 ? ((2 * $intersection) / ($countA + $countB)) : 0.0;
        $containmentA = $countA > 0 ? ($intersection / $countA) : 0.0;
        $containmentB = $countB > 0 ? ($intersection / $countB) : 0.0;

        // Persentase kemiripan representatif (kombinasi Dice & Containment tertinggi)
        $effectiveScore = max($dice, ($containmentA + $containmentB) / 2);
        $percentage = round($effectiveScore * 100, 1);

        // Temukan kalimat/blok teks identik (minimal 5 kata berturut-turut, abaikan template soal)
        $minPhraseLen = ($lenA < 10 || $lenB < 10) ? 3 : 5;
        $matchingPhrases = self::findMatchingPhrases($cleanA, $cleanB, $minPhraseLen, $templateShingles);

        return [
            'percentage'      => $percentage,
            'jaccard'         => round($jaccard * 100, 1),
            'containmentA'    => round($containmentA * 100, 1),
            'containmentB'    => round($containmentB * 100, 1),
            'matchingPhrases' => array_slice($matchingPhrases, 0, 5)
        ];
    }

    /**
     * Tokenisasi teks dan pembersihan karakter non-alfanumerik
     * Menjamin hanya mengekstrak kata-kata linguistik alami (bukan angka/koordinat/glyph ID)
     */
    public static function tokenizeAndFilter(string $text): array {
        $validUtf8 = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $lower = mb_strtolower($validUtf8, 'UTF-8');
        // Ganti tanda baca dengan spasi
        $clean = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $lower);
        if ($clean === null) {
            $clean = preg_replace('/[^a-zA-Z0-9]+/', ' ', $lower);
        }
        $words = preg_split('/\s+/', trim($clean ?? ''));
        if (!is_array($words)) return [];

        // Filter kata: HANYA ambil kata yang memiliki huruf alfabet (bukan angka/koordinat/glyph index)
        return array_values(array_filter($words, function ($w) {
            $w = trim($w);
            if ($w === '') return false;
            // WAJIB memiliki minimal satu huruf alfabet
            if (!preg_match('/\p{L}/u', $w) && !preg_match('/[a-zA-Z]/', $w)) return false;
            // Abaikan huruf tunggal acak (a, b, c)
            if (mb_strlen($w) < 2) return false;
            // Abaikan kata berulang tidak wajar (misal: sssssssssssssssssss)
            if (preg_match('/(.)\1{3,}/u', $w)) return false;
            // Abaikan kata artefak font-shifted yang menyisipkan angka di awal atau di tengah huruf (misal: 3hudqfdqjdq, 6lvwhp, 5htxluhphqw)
            if (preg_match('/^[0-9]+[a-zA-Z]/', $w) || preg_match('/[a-zA-Z]+[0-9]+[a-zA-Z]+/', $w)) return false;
            return true;
        }));
    }

    /**
     * Membentuk k-gram shingles dari daftar token kata
     */
    public static function createShingles(array $words, int $k = 4): array {
        $count = count($words);
        if ($count < $k) {
            return !empty($words) ? [md5(implode(' ', $words))] : [];
        }

        $shingles = [];
        for ($i = 0; $i <= $count - $k; $i++) {
            $slice = array_slice($words, $i, $k);
            $shingles[] = md5(implode(' ', $slice));
        }
        return $shingles;
    }

    /**
     * Menemukan potongan frasa yang identik antar dua dokumen (panjang min 5 kata)
     * Mengabaikan frasa yang berasal dari template soal / instruksi tugas
     */
    private static function findMatchingPhrases(array $wordsA, array $wordsB, int $minLen = 5, array $templateShingles = []): array {
        $matches = [];
        $dictB = [];
        $lenB = count($wordsB);

        // Petakan indeks kemunculan kata di dokumen B
        for ($j = 0; $j < $lenB; $j++) {
            $dictB[$wordsB[$j]][] = $j;
        }

        $lenA = count($wordsA);
        $i = 0;
        while ($i < $lenA) {
            $word = $wordsA[$i];
            $bestMatchLen = 0;
            $bestPhraseWords = [];

            if (isset($dictB[$word])) {
                foreach ($dictB[$word] as $startB) {
                    $matchLen = 0;
                    while (($i + $matchLen < $lenA) &&
                           ($startB + $matchLen < $lenB) &&
                           ($wordsA[$i + $matchLen] === $wordsB[$startB + $matchLen])) {
                        $matchLen++;
                    }

                    if ($matchLen >= $minLen && $matchLen > $bestMatchLen) {
                        $slice = array_slice($wordsA, $i, $matchLen);

                        // Periksa apakah frasa ini berasal dari template soal
                        $isTemplate = false;
                        if (!empty($templateShingles) && $matchLen >= 4) {
                            $phraseShingles = self::createShingles($slice, 4);
                            $templateMatchCount = 0;
                            foreach ($phraseShingles as $psh) {
                                if (isset($templateShingles[$psh])) {
                                    $templateMatchCount++;
                                }
                            }
                            if (count($phraseShingles) > 0 && ($templateMatchCount / count($phraseShingles)) >= 0.4) {
                                $isTemplate = true;
                            }
                        }

                        // Frasa WAJIB memiliki minimal 2 kata alfabet yang bermakna
                        $alphaWords = 0;
                        foreach ($slice as $sw) {
                            if (preg_match('/\p{L}/u', $sw) && mb_strlen($sw) >= 2) {
                                $alphaWords++;
                            }
                        }

                        if (!$isTemplate && $alphaWords >= 2) {
                            $bestMatchLen = $matchLen;
                            $bestPhraseWords = $slice;
                        }
                    }
                }
            }

            if ($bestMatchLen >= $minLen && !empty($bestPhraseWords)) {
                $matches[] = [
                    'wordCount' => $bestMatchLen,
                    'phrase'    => implode(' ', $bestPhraseWords)
                ];
                $i += $bestMatchLen;
            } else {
                $i++;
            }
        }

        // Urutkan potongan teks dari yang terpanjang
        usort($matches, fn($a, $b) => $b['wordCount'] <=> $a['wordCount']);
        return $matches;
    }

    /**
     * Menjalankan analisis integritas lengkap untuk satu kelas dan satu tugas:
     * 1. Deteksi residu chatbot AI pada berkas setiap mahasiswa.
     * 2. Perbandingan kemiripan berpasangan (pairwise) antar seluruh mahasiswa.
     * 3. Menyimpan hasilnya ke basis data (tabel grades).
     */
    public static function checkTaskIntegrity(string $taskId, string $classId): array {
        $students = Database::fetchAll(
            "SELECT nim, nama_mahasiswa FROM students WHERE id_kelas = ? ORDER BY nim ASC",
            [$classId]
        );

        if (empty($students)) {
            throw new Exception("Belum ada mahasiswa terdaftar di kelas ini.");
        }

        $submissionsDir = FileService::getSubmissionsDir($taskId, $classId);
        $sharedDir = FileService::getSharedSubmissionsDir($taskId);

        $studentTexts = [];
        $studentFiles = [];
        $studentFilePaths = [];
        $studentFileHashes = [];
        $studentStreamHashes = [];
        $aiScanResults = [];
        $studentNameMap = [];

        foreach ($students as $st) {
            $studentNameMap[trim(strtolower($st['nim']))] = $st['nama_mahasiswa'];
        }

        // 1. Ekstraksi teks & pemindaian AI untuk setiap mahasiswa
        foreach ($students as $st) {
            $nim = trim($st['nim']);
            $nama = trim($st['nama_mahasiswa']);

            // Cari berkas jawaban mahasiswa secara cerdas & presisi
            $subFile = FileService::findStudentSubmissionFile($taskId, $classId, $nim, $nama);
            $targetFilePath = ($subFile && !empty($subFile['path']) && file_exists($subFile['path'])) ? $subFile['path'] : '';
            $targetFileName = $subFile['name'] ?? '';

            if ($targetFilePath && file_exists($targetFilePath)) {
                $studentFilePaths[$nim] = $targetFilePath;
                $studentFiles[$nim] = $targetFileName;
                $studentFileHashes[$nim] = @hash_file('sha256', $targetFilePath) ?: '';

                $ext = strtolower(pathinfo($targetFilePath, PATHINFO_EXTENSION));
                if ($ext === 'pdf') {
                    $studentStreamHashes[$nim] = self::getPdfStreamsHash($targetFilePath);
                } elseif ($ext === 'docx') {
                    $studentStreamHashes[$nim] = self::getDocxMediaHash($targetFilePath);
                } else {
                    $studentStreamHashes[$nim] = '';
                }

                $extractedText = self::extractTextFromFile($targetFilePath);
                $studentTexts[$nim] = $extractedText;

                // Pindai Residu Bot AI
                $aiScan = self::detectAiBotResidue($extractedText);
                $aiScanResults[$nim] = $aiScan;
            } else {
                $studentFilePaths[$nim] = '';
                $studentFileHashes[$nim] = '';
                $studentStreamHashes[$nim] = '';
                $studentTexts[$nim] = '';
                $studentFiles[$nim] = '';
                $aiScanResults[$nim] = [
                    'detected'   => false,
                    'matchCount' => 0,
                    'matches'    => [],
                    'summary'    => 'Berkas belum dikumpulkan / tidak ditemukan di server.'
                ];
            }
        }

        // 2. Kumpulkan Teks Template Soal / Petunjuk Tugas untuk Difilter
        // Teks soal, instruksi penugasan, dan rubrik akan difilter keluar agar yang dinilai murni teks jawaban mahasiswa
        $templateShingles = [];

        // 2a. Dari data Tugas (Judul, Deskripsi, Rubrik, dan Dokumen Soal Acuan)
        try {
            $taskData = Database::fetchOne("SELECT judul_tugas, deskripsi, task_file_ref, rubrik_text FROM tasks WHERE id_tugas = ?", [$taskId]);
            $rawTaskTemplate = '';
            if ($taskData) {
                $rawTaskTemplate .= ' ' . ($taskData['judul_tugas'] ?? '');
                $rawTaskTemplate .= ' ' . ($taskData['deskripsi'] ?? '');
                $rawTaskTemplate .= ' ' . ($taskData['rubrik_text'] ?? '');
                $qPayload = FileService::getTaskQuestionPayload($taskId, $taskData['task_file_ref'] ?? null);
                if ($qPayload && !empty($qPayload['isTextOnly']) && !empty($qPayload['textContent'])) {
                    $rawTaskTemplate .= ' ' . $qPayload['textContent'];
                }
                // Ekstrak teks berkas soal acuan jika berupa dokumen PDF atau Word di server
                $qDir = FileService::getTaskQuestionsDir($taskId);
                if (is_dir($qDir)) {
                    $qFiles = array_diff(scandir($qDir), ['.', '..']);
                    if (!empty($qFiles)) {
                        $qPath = "{$qDir}/" . reset($qFiles);
                        $extractedQ = self::extractTextFromFile($qPath);
                        if (!empty($extractedQ)) {
                            $rawTaskTemplate .= ' ' . $extractedQ;
                        }
                    }
                }
                if (!empty($taskData['task_file_ref']) && file_exists($taskData['task_file_ref'])) {
                    $extractedRef = self::extractTextFromFile($taskData['task_file_ref']);
                    if (!empty($extractedRef)) {
                        $rawTaskTemplate .= ' ' . $extractedRef;
                    }
                }
            }
            if (!empty(trim($rawTaskTemplate))) {
                $tmplWords = self::tokenizeAndFilter($rawTaskTemplate);
                $tmplSh = self::createShingles($tmplWords, 4);
                foreach ($tmplSh as $sh) {
                    $templateShingles[$sh] = true;
                }
            }
        } catch (Throwable $e) {
            // Lanjutkan jika query task gagal
        }

        // 2b. Kamus Frasa Template Penugasan Akademik Standar (TuTur & TuRi)
        $commonAcademicTemplates = [
            // TuTur 1, 2, dst (Class Diagram, Activity Diagram, Use Case, ERD)
            'tugas terstruktur pertemuan class diagram activity diagram use case sequence erd',
            'mahasiswa mampu mengidentifikasi kelas atribut dan hubungan antarkelas',
            'serta menggambarkannya dalam class diagram sederhana menggunakan notasi uml',
            'pelajari video pembelajaran berikut sebelum mengerjakan video youtube watch',
            'ketentuan tugas dikerjakan secara individual gunakan objek studi yang sama',
            'agar analisis berkesinambungan gunakan requirement yang telah diprioritaskan',
            'jangan menambahkan fitur tanpa dasar modelkan kelas domain bukan sekadar',
            'halaman menu atau antarmuka ui boleh menggunakan diagrams draw lucidchart',
            'staruml visual paradigm tidak boleh generate dari ai diagram boleh',
            'dibuat digital pastikan teks multiplicity dan relasi dapat dibaca',
            'cantumkan asumsi yang diperlukan bedakan fakta dari asumsi soal',
            'dan langkah pengerjaan tentukan kelas tentukan kelas paling penting',
            'pilih konsep objek domain bukan nama halaman atau menu aplikasi',
            'tentukan atribut tuliskan minimal atribut untuk setiap kelas cantumkan',
            'nama atribut dan tipe data contoh nama string tanggal date jumlah integer',
            'tentukan hubungan antarkelas hubungkan kelas kelas yang memang memiliki hubungan',
            'beri penjelasan singkat dan multiplicity jika belum yakin jenis relasinya',
            'gunakan association gambar class diagram buat satu diagram yang memuat',
            'kelas dengan nama jelas minimal atribut per kelas beserta tipe data',
            'relasi antarkelas dan multiplicity yang sesuai gunakan kotak kelas nama',
            'kelas dan atribut operasi metode tidak diwajibkan pada tugas sederhana ini',
            'penjelasan singkat mengapa anda memilih kelas kelas tersebut jelaskan satu',
            'hubungan antarkelas dan arti multiplicity nya sebutkan satu asumsi yang',
            'digunakan saat membuat diagram kriteria penilaian identifikasi kelas',
            'atribut relasi dan multiplicity diagram dan penjelasan pengumpulan',
            'kumpulkan satu file pdf berisi jawaban dan class diagram diagram boleh',
            'dibuat terpisah lalu ditempelkan ke lembar jawaban catatan fokus tugas',
            'adalah memahami kelas atribut relasi dan multiplicity',
            'komponen isian nama mahasiswa nim kelas objek studi nama sistem tanggal pengumpulan',

            // TuRi 1, 2, dst (Requirement Engineering, MoSCoW, Acceptance Criteria, Traceability Matrix)
            'analisis dan perancangan sistem apsi pertemuan prioritas acceptance criteria validasi dan traceability kebutuhan',
            'template tugas mandiri turi deskripsi dan tujuan turi turi merupakan tugas mandiri yang melanjutkan hasil analisis pada pertemuan',
            'mahasiswa tidak perlu mengulang proses elicitation dari awal gunakan hasil sebelumnya dari problem statement evidence stakeholder scope system boundary dan daftar requirement',
            'sebagai bahan untuk memperbaiki memprioritaskan memvalidasi dan menelusuri requirement output akhir turi harus menunjukkan bahwa setiap requirement memiliki dasar yang jelas',
            'prioritas yang dapat dijelaskan acceptance criteria yang dapat diperiksa status validasi serta hubungan yang dapat ditelusuri ke masalah stakeholder dan evidence',
            'petunjuk pengerjaan kerjakan secara individual meskipun objek studi dapat sama dengan anggota kelompok gunakan objek studi yang sama dan pertahankan kesinambungan dengan hasil tugas sebelumnya',
            'jangan membuat requirement berdasarkan asumsi semata setiap requirement harus memiliki dasar dari problem statement stakeholder atau evidence',
            'periksa kembali apakah requirement masih berada dalam scope system boundary yang telah ditetapkan gunakan id requirement yang konsisten misalnya fr untuk functional requirement dan nfr untuk non functional requirement',
            'prioritas harus disertai alasan bukan hanya label must should could won acceptance criteria harus dapat digunakan untuk memeriksa apakah requirement telah terpenuhi',
            'rtm awal harus memperlihatkan hubungan requirement dengan masalah stakeholder dan evidence review dan spesifikasi requirement',
            'pilih requirement dari hasil pertemuan kemudian perbaiki rumusannya agar spesifik jelas relevan layak dan dapat diverifikasi jangan langsung menambahkan fitur baru tanpa dasar evidence',
            'ringkasan requirement yang digunakan id jenis requirement stakeholder dasar evidence fungsional non fungsional sistem',
            'panduan singkat must have sangat penting agar masalah utama dapat ditangani atau sistem dapat menjalankan tujuan utamanya',
            'should have penting tetapi sistem masih dapat berjalan tanpa requirement tersebut untuk sementara',
            'could have memberikan nilai tambahan tetapi bukan kebutuhan utama won have tidak dikerjakan pada scope versi saat ini jelaskan alasan pembatasannya',
            'acceptance criteria untuk setiap requirement prioritas utama tuliskan kondisi yang memungkinkan requirement tersebut diperiksa gunakan format given when then jika sesuai',
            'id req given kondisi awal when aksi kejadian then hasil yang diharapkan hindari acceptance criteria seperti sistem mudah digunakan tanpa ukuran atau kondisi pemeriksaan',
            'kriteria harus cukup jelas sehingga pihak lain dapat memahami cara memeriksanya validasi requirement periksa kembali requirement menggunakan evidence hasil elicitation',
            'catat apakah requirement sudah dapat diterima sebagai dasar perancangan atau masih memerlukan klarifikasi sudah spesifik sudah terukur sudah realistis konsisten dengan evidence status',
            'status yang dapat digunakan valid perlu klarifikasi direvisi tidak digunakan requirement traceability matrix rtm awal rtm digunakan untuk menelusuri hubungan antara masalah evidence stakeholder dan requirement',
            'gunakan id yang konsisten agar hubungan antarartefak mudah diperiksa req id problem id stakeholder evidence id priority acceptance criteria id status ringkasan hasil analisis',
            'tuliskan kesimpulan singkat perubahan utama pada requirement setelah dilakukan review dan spesifikasi prioritas requirement yang paling krusial untuk diselesaikan terlebih dahulu',
            'catatan validasi hal yang masih memerlukan klarifikasi atau konfirmasi lebih lanjut manfaat rtm yang dirasakan dalam menjaga konsistensi perancangan',
            'prioritas requirement gunakan pendekatan moscow sebagai teknik praktis must have should have could have dan won have untuk scope saat ini prioritas harus mempertimbangkan dampak terhadap masalah kebutuhan stakeholder dan batasan scope id req prioritas alasan penetapan prioritas konsekuensi jika ditunda',
            'catatan penting untuk pertemuan hasil turi akan menjadi input untuk tahap pemodelan pada pertemuan karena itu pastikan requirement yang dipertahankan sudah cukup jelas dan tervalidasi untuk diturunkan menjadi aktor use case dan use case specification',
            'contoh id untuk problem untuk evidence ac untuk acceptance criteria ringkasan hasil analisis tuliskan ringkasan singkat paragraf pertanyaan jawaban requirement mana yang menjadi prioritas tertinggi dan mengapa',
            'alternatif jika given when then tidak cocok id req acceptance criteria yang dapat diverifikasi'
        ];
        foreach ($commonAcademicTemplates as $tmplPhrase) {
            $tWords = self::tokenizeAndFilter($tmplPhrase);
            $tSh = self::createShingles($tWords, 4);
            foreach ($tSh as $sh) {
                $templateShingles[$sh] = true;
            }
        }

        // Tambahkan variasi Caesar-shift (+1 s.d. +4) dari kata kunci judul template tugas untuk mencegah false positive pada PDF dengan font subset tanpa CMap
        $headingKeywords = [
            'analisis dan perancangan sistem',
            'deskripsi dan tujuan turi',
            'petunjuk pengerjaan review dan spesifikasi requirement',
            'prioritas requirement acceptance criteria validasi requirement',
            'requirement traceability matrix awal ringkasan hasil analisis'
        ];
        foreach ($headingKeywords as $hk) {
            foreach ([1, 2, 3, 4] as $shift) {
                $shiftedWords = [];
                foreach (explode(' ', $hk) as $w) {
                    $sw = '';
                    for ($c = 0; $c < strlen($w); $c++) {
                        $ch = $w[$c];
                        if (ctype_alpha($ch)) {
                            $base = ctype_upper($ch) ? 65 : 97;
                            $sw .= chr(($base + (ord($ch) - $base + $shift) % 26));
                        } else {
                            $sw .= $ch;
                        }
                    }
                    $shiftedWords[] = $sw;
                }
                $sSh = self::createShingles($shiftedWords, 4);
                foreach ($sSh as $sh) {
                    $templateShingles[$sh] = true;
                }
            }
        }

        // 2c. Deteksi Otomatis Korpus Kelas: Shingle yang muncul di >= 2 mahasiswa (atau >= 20% submissions)
        // Jika suatu 4-gram muncul berulang di banyak mahasiswa, pasti merupakan template soal/tabel penugasan
        $shingleFrequency = [];
        $validSubmissionsCount = 0;
        foreach ($studentTexts as $nim => $rawTxt) {
            if (empty(trim($rawTxt))) continue;
            $words = self::tokenizeAndFilter($rawTxt);
            if (!empty($words) && is_array($words) && count($words) >= 4) {
                $validSubmissionsCount++;
                $studentSh = array_unique(self::createShingles($words, 4));
                foreach ($studentSh as $sh) {
                    $shingleFrequency[$sh] = ($shingleFrequency[$sh] ?? 0) + 1;
                }
            }
        }
        if ($validSubmissionsCount >= 2) {
            $freqThreshold = max(2, (int)ceil($validSubmissionsCount * 0.20));
            foreach ($shingleFrequency as $sh => $freq) {
                if ($freq >= $freqThreshold) {
                    $templateShingles[$sh] = true;
                }
            }
        }

        // 3. Pembandingan Kemiripan Berpasangan (Pairwise Comparison)
        $pairwiseScores = []; // [nimA][nimB] => result
        $suspiciousPairs = []; // Pasangan yang terindikasi plagiasi
        $maxScores = [];      // [nim] => ['score' => float, 'targetNim' => str, 'targetNama' => str, 'phrases' => array]

        $nims = array_keys($studentFiles);
        $totalStudents = count($nims);

        // Inisialisasi max score
        foreach ($nims as $n) {
            $maxScores[$n] = [
                'score'           => 0.0,
                'targetNim'       => '',
                'targetNama'      => '',
                'matchingPhrases' => []
            ];
        }

        // Pembandingan N * (N-1) / 2
        for ($i = 0; $i < $totalStudents; $i++) {
            $nimA = $nims[$i];
            $pathA = $studentFilePaths[$nimA] ?? '';
            if (empty($pathA)) continue;

            $hashA = $studentFileHashes[$nimA] ?? '';
            $streamHashA = $studentStreamHashes[$nimA] ?? '';
            $textA = $studentTexts[$nimA] ?? '';

            for ($j = $i + 1; $j < $totalStudents; $j++) {
                $nimB = $nims[$j];
                $pathB = $studentFilePaths[$nimB] ?? '';
                if (empty($pathB)) continue;

                $hashB = $studentFileHashes[$nimB] ?? '';
                $streamHashB = $studentStreamHashes[$nimB] ?? '';
                $textB = $studentTexts[$nimB] ?? '';

                $sim = null;

                // Prioritas 1: Duplikasi Berkas Persis 100% (Salinan Langsung File / Copy-Paste Berkas)
                if (!empty($hashA) && !empty($hashB) && $hashA === $hashB) {
                    $sim = [
                        'percentage'      => 100.0,
                        'jaccard'         => 100.0,
                        'containmentA'    => 100.0,
                        'containmentB'    => 100.0,
                        'matchingPhrases' => [
                            [
                                'wordCount' => '100% Duplikat Berkas',
                                'phrase'    => 'Berkas 100% identik persis (salinan langsung file dari mahasiswa lain / copy-paste berkas).'
                            ]
                        ],
                        'detectionType'   => 'exact_file_hash'
                    ];
                }
                // Prioritas 2: Duplikasi Objek / Diagram / Gambar PDF Persis 100% (Stream Hash)
                elseif (!empty($streamHashA) && !empty($streamHashB) && $streamHashA === $streamHashB) {
                    $sim = [
                        'percentage'      => 100.0,
                        'jaccard'         => 100.0,
                        'containmentA'    => 100.0,
                        'containmentB'    => 100.0,
                        'matchingPhrases' => [
                            [
                                'wordCount' => '100% Objek PDF',
                                'phrase'    => 'Seluruh objek diagram/gambar dalam PDF identik persis (salinan gambar/vektor yang sama).'
                            ]
                        ],
                        'detectionType'   => 'pdf_stream_hash'
                    ];
                }
                // Prioritas 3: Analisis Kesamaan Teks Dokumen (Shingling & Jaccard/Dice)
                elseif (!empty($textA) && !empty($textB)) {
                    $sim = self::calculateSimilarity($textA, $textB, 4, $templateShingles);
                }
                else {
                    $sim = [
                        'percentage'      => 0.0,
                        'jaccard'         => 0.0,
                        'containmentA'    => 0.0,
                        'containmentB'    => 0.0,
                        'matchingPhrases' => []
                    ];
                }

                $pct = $sim['percentage'];

                $pairwiseScores[$nimA][$nimB] = $sim;
                $pairwiseScores[$nimB][$nimA] = $sim;

                $nameA = $studentNameMap[trim(strtolower($nimA))] ?? $nimA;
                $nameB = $studentNameMap[trim(strtolower($nimB))] ?? $nimB;

                // Update max score untuk A
                if ($pct > $maxScores[$nimA]['score']) {
                    $maxScores[$nimA] = [
                        'score'           => $pct,
                        'targetNim'       => $nimB,
                        'targetNama'      => $nameB,
                        'matchingPhrases' => $sim['matchingPhrases']
                    ];
                }

                // Update max score untuk B
                if ($pct > $maxScores[$nimB]['score']) {
                    $maxScores[$nimB] = [
                        'score'           => $pct,
                        'targetNim'       => $nimA,
                        'targetNama'      => $nameA,
                        'matchingPhrases' => $sim['matchingPhrases']
                    ];
                }

                // Jika kemiripan cukup signifikan (>= 40%)
                if ($pct >= 40.0) {
                    $suspiciousPairs[] = [
                        'nimA'            => $nimA,
                        'namaA'           => $nameA,
                        'fileNameA'       => $studentFiles[$nimA] ?? '-',
                        'nimB'            => $nimB,
                        'namaB'           => $nameB,
                        'fileNameB'       => $studentFiles[$nimB] ?? '-',
                        'percentage'      => $pct,
                        'jaccard'         => $sim['jaccard'],
                        'severity'        => ($pct >= 70.0) ? 'Kritis' : 'Sedang',
                        'matchingPhrases' => $sim['matchingPhrases']
                    ];
                }
            }
        }

        // Urutkan pasangan mencurigakan dari persentase tertinggi
        usort($suspiciousPairs, fn($a, $b) => $b['percentage'] <=> $a['percentage']);

        // 3. Simpan Hasil Analisis ke Basis Data (Tabel grades)
        $aiDetectedCount = 0;
        $highPlagCount = 0;
        $mediumPlagCount = 0;
        $cleanCount = 0;
        $totalWithFiles = 0;

        foreach ($students as $st) {
            $nim = $st['nim'];
            $nama = $st['nama_mahasiswa'];
            // Mahasiswa dianggap memiliki berkas jika berkas fisiknya ditemukan di server
            $hasFile = !empty($studentFiles[$nim]);
            if ($hasFile) $totalWithFiles++;

            $aiInfo = $aiScanResults[$nim];
            $isAi = $aiInfo['detected'] ? 1 : 0;
            if ($isAi) $aiDetectedCount++;

            $maxSim = $maxScores[$nim]['score'];
            if ($hasFile) {
                if ($maxSim >= 70.0) {
                    $highPlagCount++;
                } elseif ($maxSim >= 40.0) {
                    $mediumPlagCount++;
                } else {
                    $cleanCount++;
                }
            }

            $aiDetailsJson = json_encode($aiInfo, JSON_UNESCAPED_UNICODE);
            $simDetailsJson = json_encode([
                'highestMatch'    => $maxScores[$nim],
                'matchingPhrases' => $maxScores[$nim]['matchingPhrases']
            ], JSON_UNESCAPED_UNICODE);

            // Periksa apakah baris nilai sudah ada
            $existing = Database::fetchOne(
                "SELECT id_nilai FROM grades WHERE id_tugas = ? AND id_kelas = ? AND LOWER(nim) = LOWER(?)",
                [$taskId, $classId, $nim]
            );

            // Jika mahasiswa memiliki berkas, simpan skor kemiripan (meskipun 0.0 agar terdata sebagai 'Bersih', bukan 'null/Belum Dicek')
            $storedScore = $hasFile ? (float)$maxSim : null;
            $storedTargetNim = ($hasFile && $maxSim > 0) ? ($maxScores[$nim]['targetNim'] ?: null) : null;

            if ($existing) {
                Database::execute(
                    "UPDATE grades SET similarity_score = ?, similarity_target_nim = ?, similarity_details = ?, ai_detected = ?, ai_detected_details = ? WHERE id_nilai = ?",
                    [
                        $storedScore,
                        $storedTargetNim,
                        $simDetailsJson,
                        $isAi,
                        $aiDetailsJson,
                        $existing['id_nilai']
                    ]
                );
            } else {
                $gradeId = Helper::generateId('NIL');
                Database::execute(
                    "INSERT INTO grades (id_nilai, id_tugas, id_kelas, nim, nama_mahasiswa, file_name, similarity_score, similarity_target_nim, similarity_details, ai_detected, ai_detected_details, status, waktu_penilaian, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Belum Dinilai', '', ?)",
                    [
                        $gradeId,
                        $taskId,
                        $classId,
                        $nim,
                        $nama,
                        $studentFiles[$nim] ?? '',
                        $storedScore,
                        $storedTargetNim,
                        $simDetailsJson,
                        $isAi,
                        $aiDetailsJson,
                        date('Y-m-d H:i:s')
                    ]
                );
            }
        }

        // Daftar mahasiswa yang terindikasi AI
        $aiFlaggedStudents = [];
        foreach ($students as $st) {
            $nim = $st['nim'];
            if (!empty($aiScanResults[$nim]['detected'])) {
                $aiFlaggedStudents[] = [
                    'nim'      => $nim,
                    'nama'     => $st['nama_mahasiswa'],
                    'fileName' => $studentFiles[$nim] ?? '-',
                    'aiScan'   => $aiScanResults[$nim]
                ];
            }
        }

        return [
            'success'           => true,
            'taskId'            => $taskId,
            'classId'           => $classId,
            'stats'             => [
                'totalStudents'       => count($students),
                'totalWithFiles'      => $totalWithFiles,
                'aiDetectedCount'     => $aiDetectedCount,
                'highPlagiarismCount' => $highPlagCount,
                'mediumPlagCount'     => $mediumPlagCount,
                'cleanCount'          => $cleanCount,
                'analyzedAt'          => date('d/m/Y H:i:s')
            ],
            'suspiciousPairs'   => $suspiciousPairs,
            'aiFlaggedStudents' => $aiFlaggedStudents,
            'maxScores'         => $maxScores,
            'studentFiles'      => $studentFiles,
            'message'           => "Analisis integritas selesai: {$aiDetectedCount} terindikasi AI, " . count($suspiciousPairs) . " pasangan kemiripan tinggi ditemukan."
        ];
    }
}
