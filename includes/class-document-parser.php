<?php
/**
 * Document Text Extraction
 *
 * Pure PHP extraction of text from PDF, DOCX, XLSX, and TXT files.
 * No external binaries or Composer packages required.
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_Document_Parser {

    const MAX_EXTRACTED_CHARS = 16000;
    const MIN_TEXT_FOR_OCR_FALLBACK = 80; // if less than this, try OCR

    /**
     * Extract text from a document file.
     *
     * @param string $file_path  Absolute path to the uploaded file
     * @param string $mime_type  MIME type from finfo
     * @return string  Extracted text (max MAX_EXTRACTED_CHARS chars)
     */
    public static function extract_text($file_path, $mime_type) {
        if (!file_exists($file_path) || !is_readable($file_path)) {
            error_log('[lisun online chat] Document parser: file not found or unreadable: ' . $file_path);
            return '';
        }

        switch ($mime_type) {
            case 'application/pdf':
                $text = self::parse_pdf($file_path);
                break;
            case 'application/vnd.openxmlformats-officedocument.wordprocessingml.document':
                $text = self::parse_docx($file_path);
                break;
            case 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet':
                $text = self::parse_xlsx($file_path);
                break;
            case 'text/plain':
                $text = self::parse_txt($file_path);
                break;
            default:
                // Also try based on extension as fallback
                $ext = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
                switch ($ext) {
                    case 'pdf':  $text = self::parse_pdf($file_path);  break;
                    case 'docx':
                    case 'doc':  $text = self::parse_docx($file_path); break;
                    case 'xlsx':
                    case 'xls':  $text = self::parse_xlsx($file_path); break;
                    case 'txt':  $text = self::parse_txt($file_path);  break;
                    default:     $text = '';
                }
                break;
        }

        $text = trim($text);
        $is_pdf = ($mime_type === 'application/pdf' || strtolower(pathinfo($file_path, PATHINFO_EXTENSION)) === 'pdf');

        // If text extraction produced very little OR text looks garbled, try OCR
        $text_len = mb_strlen($text);
        // Garbled detection: text has very few actual English words (>3 letters)
        // or consists mostly of random ASCII symbols
        $word_count = preg_match_all('/\b[a-zA-Z]{3,}\b/', $text);
        $looks_garbled = ($text_len > 0 && $word_count < 10 && !preg_match('/[a-zA-Z]{5,}/', $text));
        if ($is_pdf && ($text_len < self::MIN_TEXT_FOR_OCR_FALLBACK || $looks_garbled)) {
            error_log('[lisun online chat] Document parser: text extraction yielded ' . $text_len . ' chars' . ($looks_garbled ? ' (looks garbled)' : '') . ' — trying OCR fallback');
            $ocr_text = self::ocr_pdf_via_vision($file_path);
            if (!empty($ocr_text)) {
                $text = $ocr_text;
                error_log('[lisun online chat] Document parser: OCR fallback extracted ' . mb_strlen($text) . ' chars');
            } else {
                error_log('[lisun online chat] Document parser: OCR fallback also failed');
            }
        }

        if (!empty($text)) {
            $text = self::truncate_text($text, self::MAX_EXTRACTED_CHARS);
        }

        return $text;
    }

    /* ══════════════════════════════════════════════════════════════
       PDF Parser
       ══════════════════════════════════════════════════════════════ */

    /**
     * Extract text from a PDF using pure PHP.
     *
     * Strategy:
     * 1. Find all PDF objects with streams
     * 2. Decompress FlateDecode streams
     * 3. Extract BT...ET text blocks
     * 4. Parse Tj/TJ/'/" text operators
     * 5. Fallback: regex scan for parenthesized text
     */
    private static function parse_pdf($file_path) {
        $content = @file_get_contents($file_path);
        if (empty($content)) return '';

        // Check for encryption
        if (preg_match('/\/Encrypt\s+\d+\s+\d+\s+R/i', $content)) {
            error_log('[lisun online chat] Document parser: PDF is encrypted, cannot extract text');
            return '[This PDF is password-protected. Please share an unprotected copy or describe the contents directly.]';
        }

        $text = '';

        // Find all stream objects
        // PDF object format: N N obj ... endobj
        if (preg_match_all('/(\d+\s+\d+\s+obj.*?endobj)/s', $content, $obj_matches)) {
            foreach ($obj_matches[1] as $obj) {
                // Check if this object has a stream
                if (!preg_match('/\bstream\s*\n(.*?)endstream/s', $obj, $stream_match)) {
                    continue;
                }

                $stream_data = $stream_match[1];
                // Strip trailing \n before endstream and leading \n after "stream\n"
                $stream_data = preg_replace('/\n$/', '', $stream_data);

                // Decode stream data through the filter chain
                $decoded = self::decode_pdf_stream($stream_data, $obj);
                if ($decoded === false) {
                    continue; // Can't decode — skip this stream
                }

                // Extract text from the decoded stream content
                $text .= self::extract_text_from_pdf_stream($decoded) . "\n";
            }
        }

        $text = trim($text);

        // Fallback: if no text found, try scanning raw content for parenthesized strings
        if (empty($text)) {
            $text = self::pdf_fallback_extract($content);
        }

        // Clean up: collapse multiple spaces, normalize newlines
        $text = preg_replace('/[ \t]{2,}/', ' ', $text);
        $text = preg_replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }

    /**
     * Decode a PDF stream through its filter chain.
     *
     * Handles: FlateDecode, ASCII85Decode, and combinations like
     * [/ASCII85Decode /FlateDecode].
     *
     * @param string $stream_data  Raw stream bytes
     * @param string $obj_dict     The full PDF object (for reading /Filter)
     * @return string|false  Decoded data, or false on failure
     */
    private static function decode_pdf_stream($stream_data, $obj_dict) {
        // Strip trailing newline (PDF spec)
        $stream_data = preg_replace('/\n$/', '', $stream_data);

        // Determine the filter chain
        $filters = [];
        if (preg_match('/\/Filter\s*\[([^\]]+)\]/i', $obj_dict, $fm)) {
            // Multiple filters: [/ASCII85Decode /FlateDecode]
            $filter_str = $fm[1];
            if (preg_match_all('/\/(\w+)/', $filter_str, $names)) {
                $filters = $names[1];
            }
        } elseif (preg_match('/\/Filter\s*\/(\w+)/i', $obj_dict, $fm)) {
            // Single filter: /FlateDecode
            $filters = [$fm[1]];
        }

        $data = $stream_data;

        // Apply filters in order (PDF applies them left-to-right)
        foreach ($filters as $filter) {
            switch (strtolower($filter)) {
                case 'ascii85decode':
                case 'a85':
                    $data = self::ascii85_decode($data);
                    if ($data === false) return false;
                    break;

                case 'flatedecode':
                case 'fl':
                    $decoded = @gzuncompress($data);
                    if ($decoded === false) {
                        $decoded = @zlib_decode($data);
                    }
                    if ($decoded === false) return false;
                    $data = $decoded;
                    break;

                case 'lzwdecode':
                case 'lzw':
                    // LZW is rare in modern PDFs — skip
                    return false;

                // Skip unknown filters (like /DCTDecode for images)
                default:
                    // If it's an image codec, the stream is binary — skip
                    if (in_array(strtolower($filter), ['dctdecode', 'jpxdecode', 'jbig2decode', 'ccittfaxdecode', 'runlengthdecode'])) {
                        return false;
                    }
                    // For other unknown filters, leave data as-is
                    break;
            }
        }

        return $data;
    }

    /**
     * Decode ASCII85-encoded data (a85 / Ascii85).
     *
     * ASCII85 encodes 4 bytes into 5 printable ASCII chars.
     * Used by ReportLab and other PDF generators.
     */
    private static function ascii85_decode($data) {
        // Remove whitespace
        $data = preg_replace('/\s+/', '', $data);

        // Find the ~> end marker
        $end = strpos($data, '~>');
        if ($end !== false) {
            $data = substr($data, 0, $end);
        }

        if (empty($data)) return '';

        $result = '';
        $len = strlen($data);
        $i = 0;

        while ($i < $len) {
            // 'z' represents 4 zero bytes
            if ($data[$i] === 'z') {
                $result .= "\x00\x00\x00\x00";
                $i++;
                continue;
            }

            // Collect up to 5 chars
            $chunk = '';
            $chunk_len = 0;
            while ($chunk_len < 5 && $i < $len) {
                $c = $data[$i];
                $ord = ord($c);
                if ($ord >= 33 && $ord <= 117) { // '!' to 'u'
                    $chunk .= $c;
                    $chunk_len++;
                }
                $i++;
            }

            if ($chunk_len === 0) break;

            // Pad with max-value chars for final group
            $pad = 5 - $chunk_len;
            $chunk .= str_repeat('u', $pad);

            // Decode
            $value = 0;
            for ($j = 0; $j < 5; $j++) {
                $value = $value * 85 + (ord($chunk[$j]) - 33);
            }

            // Output 4 bytes (minus padding)
            $bytes = chr(($value >> 24) & 0xFF)
                   . chr(($value >> 16) & 0xFF)
                   . chr(($value >> 8) & 0xFF)
                   . chr($value & 0xFF);

            $result .= substr($bytes, 0, $chunk_len - $pad);
        }

        return $result;
    }

    /**
     * Extract text operators from a decoded PDF stream.
     */
    private static function extract_text_from_pdf_stream($stream) {
        $text = '';

        // Find BT...ET blocks
        if (preg_match_all('/BT\s*(.*?)\s*ET/s', $stream, $bt_matches)) {
            foreach ($bt_matches[1] as $block) {
                $block_text = '';

                // Extract Tj operator: (text) Tj
                if (preg_match_all('/\(((?:[^()]|\\\\[()\\\nrtbf]|\\\d{1,3})*)\)\s*Tj/s', $block, $tj_matches)) {
                    foreach ($tj_matches[1] as $t) {
                        $block_text .= self::unescape_pdf_string($t) . ' ';
                    }
                }

                // Extract TJ operator array: [(text) num (text) ...] TJ
                if (preg_match_all('/\[(.*?)\]\s*TJ/s', $block, $tj_array_matches)) {
                    foreach ($tj_array_matches[1] as $arr_content) {
                        if (preg_match_all('/\(((?:[^()]|\\\\[()\\\nrtbf]|\\\d{1,3})*)\)/s', $arr_content, $inner_matches)) {
                            foreach ($inner_matches[1] as $t) {
                                $block_text .= self::unescape_pdf_string($t) . ' ';
                            }
                        }
                    }
                }

                // Extract ' operator: (text) '  (moves to next line and shows text)
                if (preg_match_all('/\(((?:[^()]|\\\\[()\\\nrtbf]|\\\d{1,3})*)\)\s*\'/s', $block, $quote_matches)) {
                    foreach ($quote_matches[1] as $t) {
                        $block_text .= self::unescape_pdf_string($t) . "\n";
                    }
                }

                // Extract " operator: (word) (pos) "
                if (preg_match_all('/\(((?:[^()]|\\\\[()\\\nrtbf]|\\\d{1,3})*)\)\s+[\d.-]+\s+[\d.-]+\s*"/s', $block, $dquote_matches)) {
                    foreach ($dquote_matches[1] as $t) {
                        $block_text .= self::unescape_pdf_string($t) . ' ';
                    }
                }

                // Extract hex strings: <hex> Tj (common in CID-encoded PDFs from ERP systems)
                if (preg_match_all('/<([0-9A-Fa-f\s]+)>\s*Tj/s', $block, $hex_matches)) {
                    foreach ($hex_matches[1] as $hex) {
                        $hex = preg_replace('/\s+/', '', $hex);
                        // Try as raw bytes first (CID encoded)
                        $decoded = @hex2bin($hex);
                        if ($decoded !== false) {
                            // Check if it looks like Big5/GBK/CJK-encoded bytes or ASCII
                            $readable = self::decode_cid_bytes($decoded);
                            if (!empty($readable)) {
                                $block_text .= $readable . ' ';
                            }
                        }
                    }
                }

                // Also try hex strings followed by TJ (CID fonts in arrays)
                if (preg_match_all('/<([0-9A-Fa-f\s]+)>/s', $block, $hex_all)) {
                    foreach ($hex_all[1] as $hex) {
                        $hex = preg_replace('/\s+/', '', $hex);
                        if (strlen($hex) < 4) continue; // skip short control codes
                        $decoded = @hex2bin($hex);
                        if ($decoded !== false) {
                            $readable = self::decode_cid_bytes($decoded);
                            if (!empty($readable)) {
                                $block_text .= $readable . ' ';
                            }
                        }
                    }
                }

                $text .= $block_text;
            }
        }

        // Fallback: scan the entire decoded stream for readable text fragments
        // (catches text outside BT/ET blocks and in complex layouts)
        if (empty(trim($text))) {
            $text = self::extract_text_from_raw_stream($stream);
        }

        return trim($text);
    }

    /**
     * Try to decode what might be CID-encoded bytes (CJK, etc.) into readable text.
     */
    private static function decode_cid_bytes($bytes) {
        $len = strlen($bytes);
        if ($len < 2) return '';

        // Try common CJK encodings
        $encodings = ['UTF-16BE', 'GBK', 'Big5', 'SJIS', 'EUC-JP', 'EUC-KR'];
        foreach ($encodings as $enc) {
            $converted = @mb_convert_encoding($bytes, 'UTF-8', $enc);
            if ($converted !== false && $converted !== $bytes) {
                // Check if result is mostly printable
                if (preg_match('/[\x{4e00}-\x{9fff}\x{3000}-\x{303f}\x{3040}-\x{30ff}\x{ac00}-\x{d7af}a-zA-Z0-9]/u', $converted)) {
                    return trim($converted);
                }
            }
        }

        // Try as Latin-1 (ISO-8859-1) — common for European PDFs
        if (preg_match('/^[\x20-\x7e\xa0-\xff]+$/', $bytes)) {
            $converted = @mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1');
            if ($converted !== false) return trim($converted);
        }

        // Try as raw UTF-8
        if (preg_match('//u', $bytes)) {
            $filtered = preg_replace('/[^\P{C}\n\r\t]/u', '', $bytes);
            if (trim($filtered) !== '') return trim($filtered);
        }

        return '';
    }

    /**
     * Scan a decoded PDF stream for any readable text fragments.
     * Used as fallback when structured BT/ET extraction finds nothing.
     */
    private static function extract_text_from_raw_stream($stream) {
        $text = '';

        // Find any parenthesized strings that look like text
        if (preg_match_all('/\(((?:[^()]|\\\\[()\\\nrtbf]|\\\d{1,3}){3,})\)/s', $stream, $m)) {
            foreach ($m[1] as $s) {
                $decoded = self::unescape_pdf_string($s);
                // Filter: must contain at least some letters or digits
                if (preg_match('/[a-zA-Z0-9]/', $decoded)) {
                    $text .= $decoded . ' ';
                }
            }
        }

        // Find any hex strings that decode to readable text
        if (preg_match_all('/<([0-9A-Fa-f]{4,})>/s', $stream, $hm)) {
            foreach ($hm[1] as $hex) {
                $hex = preg_replace('/\s+/', '', $hex);
                $decoded = @hex2bin($hex);
                if ($decoded !== false) {
                    $readable = self::decode_cid_bytes($decoded);
                    if (!empty($readable)) {
                        $text .= $readable . ' ';
                    }
                }
            }
        }

        return trim($text);
    }

    /**
     * Unescape PDF string literal escapes: \n, \r, \t, \(, \), \\, \ddd
     */
    private static function unescape_pdf_string($str) {
        // Handle octal escapes \ddd
        $str = preg_replace_callback('/\\\\(\d{1,3})/', function($m) {
            return chr(octdec($m[1]));
        }, $str);

        // Handle special escapes
        $str = str_replace(
            ['\\n', '\\r', '\\t', '\\b', '\\f', '\\(', '\\)', '\\\\'],
            ["\n",  "\r",  "\t",  "\b",  "\f",  '(',   ')',   '\\'],
            $str
        );

        // Remove any remaining backslash-escaped characters (replace with the char)
        $str = preg_replace('/\\\\(.)/', '$1', $str);

        return $str;
    }

    /**
     * Fallback: crude text extraction by finding parenthesized strings
     * in the raw PDF content. Less accurate but catches text that
     * wasn't found by the structured BT/ET approach.
     */
    private static function pdf_fallback_extract($content) {
        $text = '';

        // Look for page content streams (between "BT" and "ET" in the raw content)
        if (preg_match_all('/BT(.*?)ET/s', $content, $bt_matches)) {
            foreach ($bt_matches[1] as $block) {
                if (preg_match_all('/\(((?:[^()]{1,200}))\)/s', $block, $m)) {
                    foreach ($m[1] as $t) {
                        // Filter out binary/non-printable content
                        if (preg_match('/[^\x09\x0a\x0d\x20-\x7e\x80-\xff]/', $t)) continue;
                        if (strlen($t) < 2) continue;
                        $text .= self::unescape_pdf_string($t) . ' ';
                    }
                }
            }
        }

        return trim($text);
    }

    /* ══════════════════════════════════════════════════════════════
       PDF OCR via Vision LLM (fallback for scanned/image-based PDFs)
       ══════════════════════════════════════════════════════════════ */

    /**
     * Attempt to extract text from a PDF by pulling out embedded images and
     * sending them to the Vision LLM for reading.
     *
     * This handles scanned PDFs and PDFs where text is stored as images.
     *
     * @param string $file_path  Absolute path to the PDF file
     * @return string  OCR-extracted text, or empty on failure
     */
    private static function ocr_pdf_via_vision($file_path) {
        $images = self::extract_images_from_pdf($file_path);
        if (empty($images)) {
            error_log('[lisun online chat] OCR fallback: no extractable images found in PDF');
            return '';
        }

        // Get a vision provider
        $provider = self::get_ocr_vision_provider();
        if (!$provider) {
            error_log('[lisun online chat] OCR fallback: no vision provider available');
            return '';
        }

        // Limit to first 3 pages to avoid excessive API calls
        $images = array_slice($images, 0, 3);
        $all_text = '';

        foreach ($images as $i => $img_path) {
            $page_num = $i + 1;
            $url = self::save_temp_image_and_get_url($img_path);
            if (!$url) continue;

            $ocr_text = self::vision_ocr_page($provider, $url, $page_num);
            if (!empty($ocr_text)) {
                $all_text .= $ocr_text . "\n\n";
            }
            // Clean up temp file
            @unlink($img_path);
        }

        return trim($all_text);
    }

    /**
     * Extract embedded JPEG images from a PDF file.
     *
     * Scans for image XObjects with DCTDecode filter (raw JPEG data).
     * Returns paths to temporary files containing the extracted JPEGs.
     *
     * @param string $file_path
     * @return array  Paths to temporary JPEG files
     */
    private static function extract_images_from_pdf($file_path) {
        $content = @file_get_contents($file_path);
        if (empty($content)) return [];

        $images = [];
        $upload_dir = wp_upload_dir();
        $tmp_dir = $upload_dir['basedir'] . '/lisun-chat/tmp';
        if (!is_dir($tmp_dir)) {
            wp_mkdir_p($tmp_dir);
        }

        // Strategy 1: DCTDecode streams (raw JPEG data embedded in PDF)
        if (preg_match_all('/(\d+\s+\d+\s+obj.*?endobj)/s', $content, $obj_matches)) {
            foreach ($obj_matches[1] as $obj) {
                // Look for image XObjects with DCTDecode
                if (!preg_match('/\/Type\s*\/XObject/i', $obj)) continue;
                if (!preg_match('/\/Subtype\s*\/Image/i', $obj)) continue;
                if (!preg_match('/\/Filter\s*\/DCTDecode/i', $obj)) continue;

                // Extract stream data
                if (!preg_match('/\bstream\s*\n(.*?)endstream/s', $obj, $stream_match)) continue;
                $stream_data = $stream_match[1];
                $stream_data = preg_replace('/\n$/', '', $stream_data);

                // DCTDecode = raw JPEG data, write directly
                $tmp_file = $tmp_dir . '/ocr_page_' . count($images) . '.jpg';
                if (@file_put_contents($tmp_file, $stream_data)) {
                    $images[] = $tmp_file;
                }
            }
        }

        // Strategy 1b: brute-force JPEG magic bytes scan
        // Works even when objects are inside compressed object streams (PDF 1.5+)
        if (empty($images)) {
            $offset = 0;
            while (($jpeg_start = strpos($content, "\xFF\xD8\xFF", $offset)) !== false) {
                $jpeg_end = strpos($content, "\xFF\xD9", $jpeg_start);
                if ($jpeg_end === false) break;
                $jpeg_data = substr($content, $jpeg_start, $jpeg_end - $jpeg_start + 2);
                // Only keep images that look like document pages (> 50KB or > 500px equivalent)
                if (strlen($jpeg_data) > 20000) {
                    $tmp_file = $tmp_dir . '/ocr_page_brute_' . count($images) . '.jpg';
                    if (@file_put_contents($tmp_file, $jpeg_data)) {
                        $images[] = $tmp_file;
                    }
                }
                $offset = $jpeg_end + 2;
                if (count($images) >= 3) break; // max 3 pages
            }
        }

        // Strategy 2: FlateDecode image streams (PNG-like, less common)
        if (empty($images)) {
            if (preg_match_all('/(\d+\s+\d+\s+obj.*?endobj)/s', $content, $obj_matches)) {
                foreach ($obj_matches[1] as $obj) {
                    if (!preg_match('/\/Type\s*\/XObject/i', $obj)) continue;
                    if (!preg_match('/\/Subtype\s*\/Image/i', $obj)) continue;
                    if (!preg_match('/\/Filter\s*\/FlateDecode/i', $obj)) continue;

                    // Get image dimensions
                    if (!preg_match('/\/Width\s+(\d+)/i', $obj, $wm)) continue;
                    if (!preg_match('/\/Height\s+(\d+)/i', $obj, $hm)) continue;
                    $width = (int) $wm[1];
                    $height = (int) $hm[1];
                    if ($width < 100 || $height < 100) continue; // skip tiny images (logos, stamps)

                    // Get bits per component and color space
                    $bpc = 8;
                    if (preg_match('/\/BitsPerComponent\s+(\d+)/i', $obj, $bm)) {
                        $bpc = (int) $bm[1];
                    }
                    $colors = 3; // assume RGB
                    if (preg_match('/\/DeviceGray/i', $obj)) $colors = 1;

                    if (!preg_match('/\bstream\s*\n(.*?)endstream/s', $obj, $stream_match)) continue;
                    $stream_data = $stream_match[1];
                    $stream_data = preg_replace('/\n$/', '', $stream_data);

                    $decoded = @gzuncompress($stream_data);
                    if ($decoded === false) $decoded = @zlib_decode($stream_data);
                    if ($decoded === false) continue;

                    // Build a simple BMP and save
                    $bmp = self::raw_to_bmp($decoded, $width, $height, $bpc, $colors);
                    if ($bmp) {
                        $tmp_file = $tmp_dir . '/ocr_page_' . count($images) . '.bmp';
                        if (@file_put_contents($tmp_file, $bmp)) {
                            $images[] = $tmp_file;
                        }
                    }
                }
            }
        }

        return $images;
    }

    /**
     * Convert raw pixel data to a BMP file.
     * Only handles 24-bit RGB and 8-bit grayscale.
     */
    private static function raw_to_bmp($data, $width, $height, $bpc, $colors) {
        if ($bpc !== 8) return null; // only handle 8-bit

        $row_size = (int) ceil(($width * $colors * 8) / 32) * 4;
        $expected_size = $row_size * $height;

        if (strlen($data) < $expected_size) return null;

        // BMP file header
        $file_size = 54 + $expected_size;
        $bmp = '';
        $bmp .= 'BM';                          // signature
        $bmp .= pack('V', $file_size);        // file size
        $bmp .= pack('v', 0);                  // reserved1
        $bmp .= pack('v', 0);                  // reserved2
        $bmp .= pack('V', 54);                 // data offset

        // DIB header (BITMAPINFOHEADER)
        $bmp .= pack('V', 40);                 // header size
        $bmp .= pack('V', $width);             // width
        $bmp .= pack('V', $height);            // height
        $bmp .= pack('v', 1);                  // planes
        $bmp .= pack('v', $colors * 8);        // bits per pixel
        $bmp .= pack('V', 0);                  // compression (BI_RGB)
        $bmp .= pack('V', $expected_size);     // image size
        $bmp .= pack('V', 2835);               // X pixels per meter (72 DPI)
        $bmp .= pack('V', 2835);               // Y pixels per meter
        $bmp .= pack('V', 0);                  // colors in palette
        $bmp .= pack('V', 0);                  // important colors

        // Pixel data — BMP is stored bottom-to-top, so reverse rows
        for ($y = $height - 1; $y >= 0; $y--) {
            $row = substr($data, $y * $row_size, $row_size);
            if ($colors === 3) {
                // Convert RGB to BGR (BMP byte order)
                $bgr = '';
                for ($x = 0; $x < $width; $x++) {
                    $bgr .= $row[$x * 3 + 2] . $row[$x * 3 + 1] . $row[$x * 3];
                }
                $bmp .= $bgr;
            } else {
                // Grayscale — each byte is a BGR triple
                $bgr = '';
                for ($x = 0; $x < $width; $x++) {
                    $bgr .= $row[$x] . $row[$x] . $row[$x];
                }
                $bmp .= $bgr;
            }
            // Padding to row_size
            $pad = $row_size - ($width * $colors);
            if ($pad > 0) $bmp .= str_repeat("\x00", $pad);
        }

        return $bmp;
    }

    /**
     * Save a local image file to a publicly accessible location and return its URL.
     */
    private static function save_temp_image_and_get_url($tmp_path) {
        $upload_dir = wp_upload_dir();
        $lisun_dir = $upload_dir['basedir'] . '/lisun-chat/' . date('Y/m');
        if (!is_dir($lisun_dir)) wp_mkdir_p($lisun_dir);

        $filename = 'ocr_' . uniqid() . '.' . pathinfo($tmp_path, PATHINFO_EXTENSION);
        $dest = $lisun_dir . '/' . $filename;
        if (!@copy($tmp_path, $dest)) return null;

        return $upload_dir['baseurl'] . '/lisun-chat/' . date('Y/m') . '/' . $filename;
    }

    /**
     * Get a vision-capable provider for OCR.
     */
    private static function get_ocr_vision_provider() {
        $registry = [
            'openai' => 'LISUN_Online_Chat_OpenAI_Provider',
            'doubao' => 'LISUN_Online_Chat_Doubao_Provider',
        ];
        $order = get_option('lisun_online_provider_order', 'deepseek,openai,anthropic,gemini,grok,doubao');
        $ids = array_map('trim', explode(',', $order));

        foreach ($ids as $id) {
            if (!isset($registry[$id])) continue;
            $class = $registry[$id];
            $provider = new $class();
            if ($provider->has_credentials()) return $provider;
        }

        foreach (['openai', 'doubao'] as $id) {
            if (isset($registry[$id])) {
                $class = $registry[$id];
                $provider = new $class();
                if ($provider->has_credentials()) return $provider;
            }
        }

        return null;
    }

    /**
     * Send a single page image to the Vision LLM for text extraction.
     */
    private static function vision_ocr_page($provider, $image_url, $page_num) {
        $endpoint = ($provider->get_id() === 'doubao')
            ? 'https://ark.cn-beijing.volces.com/api/v3/chat/completions'
            : 'https://api.openai.com/v1/chat/completions';

        $body = [
            'model'       => $provider->get_model(),
            'temperature' => 0.1,
            'max_tokens'  => 2048,
            'messages'    => [
                ['role' => 'system', 'content' => 'You are an OCR engine. Extract ALL text from the document image. Output every word, number, table row, and line item exactly as it appears. Preserve the document structure (tables as TSV, line items on separate lines). Do NOT summarize or omit anything.'],
                ['role' => 'user', 'content' => [
                    ['type' => 'text', 'text' => "Extract ALL text from this document page {$page_num}. Include every line item, quantity, model number, price, and specification exactly as written."],
                    ['type' => 'image_url', 'image_url' => ['url' => $image_url]],
                ]],
            ],
        ];

        $response = wp_remote_post($endpoint, [
            'timeout' => 45,
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $provider->get_api_key(),
            ],
            'body' => json_encode($body),
        ]);

        if (is_wp_error($response)) return '';
        $status = wp_remote_retrieve_response_code($response);
        if ($status !== 200) return '';

        $data = json_decode(wp_remote_retrieve_body($response), true);
        return $data['choices'][0]['message']['content'] ?? '';
    }

    /* ══════════════════════════════════════════════════════════════
       DOCX Parser
       ══════════════════════════════════════════════════════════════ */

    /**
     * Extract text from a DOCX file (Office Open XML).
     */
    private static function parse_docx($file_path) {
        if (!class_exists('ZipArchive')) return '';

        $zip = new ZipArchive();
        if ($zip->open($file_path) !== true) {
            error_log('[lisun online chat] Document parser: cannot open DOCX as ZIP');
            return '';
        }

        $text = '';

        // Main document
        $xml = $zip->getFromName('word/document.xml');
        if ($xml !== false) {
            $text .= self::parse_docx_xml($xml);
        }

        // Headers and footers
        foreach (['word/header1.xml', 'word/header2.xml', 'word/header3.xml',
                   'word/footer1.xml', 'word/footer2.xml', 'word/footer3.xml'] as $part) {
            $xml = $zip->getFromName($part);
            if ($xml !== false) {
                $text .= "\n" . self::parse_docx_xml($xml);
            }
        }

        $zip->close();
        return trim($text);
    }

    /**
     * Parse DOCX XML content — extract text from <w:t> elements.
     */
    private static function parse_docx_xml($xml) {
        $text = '';

        // Suppress libxml errors for malformed XML
        $prev = libxml_use_internal_errors(true);

        $doc = new DOMDocument();
        if (!$doc->loadXML($xml)) {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
            return '';
        }

        libxml_use_internal_errors($prev);

        // Find all text runs
        $text_elements = $doc->getElementsByTagNameNS(
            'http://schemas.openxmlformats.org/wordprocessingml/2006/main',
            't'
        );

        // Also try without namespace (some documents omit it)
        if ($text_elements->length === 0) {
            $text_elements = $doc->getElementsByTagName('t');
        }

        foreach ($text_elements as $t) {
            $text .= $t->textContent;
        }

        // Insert newlines at paragraph boundaries
        $paragraphs = $doc->getElementsByTagNameNS(
            'http://schemas.openxmlformats.org/wordprocessingml/2006/main',
            'p'
        );
        if ($paragraphs->length === 0) {
            $paragraphs = $doc->getElementsByTagName('p');
        }

        // If we found paragraphs, rebuild text with proper spacing
        if ($paragraphs->length > 0) {
            $text = '';
            foreach ($paragraphs as $p) {
                $p_text = '';
                $t_elems = $p->getElementsByTagNameNS(
                    'http://schemas.openxmlformats.org/wordprocessingml/2006/main',
                    't'
                );
                if ($t_elems->length === 0) {
                    $t_elems = $p->getElementsByTagName('t');
                }
                foreach ($t_elems as $t) {
                    $p_text .= $t->textContent;
                }
                $text .= trim($p_text) . "\n";
            }
        }

        return trim($text);
    }

    /* ══════════════════════════════════════════════════════════════
       XLSX Parser
       ══════════════════════════════════════════════════════════════ */

    /**
     * Extract text from an XLSX file (Office Open XML spreadsheet).
     */
    private static function parse_xlsx($file_path) {
        if (!class_exists('ZipArchive')) return '';

        $zip = new ZipArchive();
        if ($zip->open($file_path) !== true) {
            error_log('[lisun online chat] Document parser: cannot open XLSX as ZIP');
            return '';
        }

        // Load shared strings
        $shared_strings = [];
        $ss_xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($ss_xml !== false) {
            $prev = libxml_use_internal_errors(true);
            $doc = new DOMDocument();
            if ($doc->loadXML($ss_xml)) {
                $si_elements = $doc->getElementsByTagNameNS(
                    'http://schemas.openxmlformats.org/spreadsheetml/2006/main',
                    'si'
                );
                if ($si_elements->length === 0) {
                    $si_elements = $doc->getElementsByTagName('si');
                }
                foreach ($si_elements as $si) {
                    $t_elems = $si->getElementsByTagNameNS(
                        'http://schemas.openxmlformats.org/spreadsheetml/2006/main',
                        't'
                    );
                    if ($t_elems->length === 0) {
                        $t_elems = $si->getElementsByTagName('t');
                    }
                    $val = '';
                    foreach ($t_elems as $t) {
                        $val .= $t->textContent;
                    }
                    $shared_strings[] = $val;
                }
            }
            libxml_use_internal_errors($prev);
        }

        // Process each worksheet
        $text = '';
        $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

        for ($i = 1; $i <= 10; $i++) {
            $sheet_xml = $zip->getFromName("xl/worksheets/sheet{$i}.xml");
            if ($sheet_xml === false) break;

            $prev = libxml_use_internal_errors(true);
            $doc = new DOMDocument();
            if (!$doc->loadXML($sheet_xml)) {
                libxml_clear_errors();
                libxml_use_internal_errors($prev);
                continue;
            }
            libxml_use_internal_errors($prev);

            $rows = $doc->getElementsByTagNameNS($ns, 'row');
            if ($rows->length === 0) {
                $rows = $doc->getElementsByTagName('row');
            }

            foreach ($rows as $row) {
                $row_text = [];
                $cells = $row->getElementsByTagNameNS($ns, 'c');
                if ($cells->length === 0) {
                    $cells = $row->getElementsByTagName('c');
                }

                foreach ($cells as $cell) {
                    $type = $cell->getAttribute('t');
                    $cell_value = '';

                    // Check for inline string
                    $is_elements = $cell->getElementsByTagNameNS($ns, 'is');
                    if ($is_elements->length === 0) {
                        $is_elements = $cell->getElementsByTagName('is');
                    }

                    if ($is_elements->length > 0) {
                        foreach ($is_elements as $is) {
                            $t_elems = $is->getElementsByTagNameNS($ns, 't');
                            if ($t_elems->length === 0) {
                                $t_elems = $is->getElementsByTagName('t');
                            }
                            foreach ($t_elems as $t_el) {
                                $cell_value .= $t_el->textContent;
                            }
                        }
                    } else {
                        // Check for <v> (value) element
                        $v_elems = $cell->getElementsByTagNameNS($ns, 'v');
                        if ($v_elems->length === 0) {
                            $v_elems = $cell->getElementsByTagName('v');
                        }

                        if ($v_elems->length > 0) {
                            $v = trim($v_elems->item(0)->textContent);
                            if ($type === 's') {
                                // Shared string reference
                                $idx = (int) $v;
                                $cell_value = $shared_strings[$idx] ?? $v;
                            } elseif ($type === 'b') {
                                // Boolean
                                $cell_value = $v === '1' ? 'TRUE' : 'FALSE';
                            } else {
                                // Number or plain text
                                $cell_value = $v;
                            }
                        }
                    }

                    $row_text[] = $cell_value;
                }

                if (!empty($row_text)) {
                    $text .= implode("\t", $row_text) . "\n";
                }
            }

            if (!empty(trim($text))) {
                $text .= "\n";
            }
        }

        $zip->close();
        return trim($text);
    }

    /* ══════════════════════════════════════════════════════════════
       TXT Parser
       ══════════════════════════════════════════════════════════════ */

    /**
     * Extract text from a plain text file with encoding detection.
     */
    private static function parse_txt($file_path) {
        $content = @file_get_contents($file_path);
        if (empty($content)) return '';

        // Check for BOM
        $bom = substr($content, 0, 3);
        if ($bom === "\xEF\xBB\xBF") {
            // UTF-8 BOM — strip it
            $content = substr($content, 3);
        } elseif (substr($content, 0, 2) === "\xFF\xFE") {
            // UTF-16 LE
            $content = @iconv('UTF-16LE', 'UTF-8//IGNORE', substr($content, 2));
        } elseif (substr($content, 0, 2) === "\xFE\xFF") {
            // UTF-16 BE
            $content = @iconv('UTF-16BE', 'UTF-8//IGNORE', substr($content, 2));
        }

        if (empty($content)) return '';

        // Detect encoding and convert to UTF-8
        $encoding = mb_detect_encoding($content, ['UTF-8', 'GBK', 'GB2312', 'GB18030', 'ISO-8859-1', 'Windows-1252', 'ASCII'], true);
        if ($encoding && $encoding !== 'UTF-8' && $encoding !== 'ASCII') {
            $converted = @mb_convert_encoding($content, 'UTF-8', $encoding);
            if ($converted !== false) {
                $content = $converted;
            }
        }

        // Normalize line endings
        $content = str_replace(["\r\n", "\r"], "\n", $content);

        return trim($content);
    }

    /* ══════════════════════════════════════════════════════════════
       Text Truncation
       ══════════════════════════════════════════════════════════════ */

    /**
     * Truncate text to a maximum character count, breaking at word boundaries.
     *
     * @param string $text       The full extracted text
     * @param int    $max_chars  Maximum characters
     * @return string
     */
    private static function truncate_text($text, $max_chars) {
        if (mb_strlen($text) <= $max_chars) {
            return $text;
        }

        // Cut at max_chars, then find the last word boundary (space or newline)
        $truncated = mb_substr($text, 0, $max_chars);
        $last_space = mb_strrpos($truncated, ' ');
        $last_newline = mb_strrpos($truncated, "\n");
        $cut_point = max($last_space ?: 0, $last_newline ?: 0);

        if ($cut_point > $max_chars * 0.7) {
            $truncated = mb_substr($truncated, 0, $cut_point);
        }

        return $truncated . "\n\n[... Document text truncated at " . $max_chars . " characters ...]";
    }
}
