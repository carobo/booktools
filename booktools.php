<?php

require_once('config.php');
require_once('ollama.php');
require_once('libgenupload.php');
require_once('zlibupload.php');
require_once('vendor/autoload.php');

class DownloadException extends Exception { }
class DecryptException extends DownloadException { }
class FileInputOutputException extends Exception { }
class UnexpectedResponseException extends Exception { }
class UploadException extends Exception { }
class FileAlreadyPresentException extends UploadException { }

final class ProgressBar {
    private int $dotsDrawn = 0;

    public function progress($resource, $download_size, $downloaded, $upload_size, $uploaded) {
        if ($upload_size > (1 << 20)) {
            $pct = ($uploaded * 100) / $upload_size;
            if ($this->dotsDrawn == 0) {
                $mb = round($upload_size / (1 << 20));
                printf("\r%94d MiB |\r", $mb);
                $this->dotsDrawn += 1;
            }
            while ($this->dotsDrawn < $pct) {
                echo '.';
                $this->dotsDrawn += 1;
            }
            if ($this->dotsDrawn == 100) {
                echo "\n";
                $this->dotsDrawn += 1;
            }
        } else if ($download_size > (1 << 20)) {
            $pct = ($downloaded * 100) / $download_size;
            if ($this->dotsDrawn == 0) {
                $mb = round($download_size / (1 << 20));
                printf("\r%94d MiB |\r", $mb);
                $this->dotsDrawn += 1;
            }
            while ($this->dotsDrawn < $pct) {
                echo '.';
                $this->dotsDrawn += 1;
            }
            if ($this->dotsDrawn == 100) {
                echo "\n";
                $this->dotsDrawn += 1;
            }
        }
    }

    public static function showFor($ch) {
        $progress = new ProgressBar();
        curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, [$progress, 'progress']);
        curl_setopt($ch, CURLOPT_NOPROGRESS, false);
        curl_setopt($ch, CURLOPT_UPLOAD_BUFFERSIZE, 1 << 20);
    }
}

function random_ip() {
    return sprintf("%d.%d.%d.%d", rand(1, 255), rand(0, 255), rand(0, 255), rand(1, 254));
}

function stripXML($response) {
    return preg_replace('~<\?xml version=.*~s', '', $response);
}

function httpSave($url, $postfields=null, $headers=[]) {
    $domain = parse_url($url, PHP_URL_HOST);
    $scheme = parse_url($url, PHP_URL_SCHEME);
    $origin = "$scheme://$domain";

    $url_path = parse_url($url, PHP_URL_PATH);
    if (empty($url_path) || str_ends_with($url_path, '/')) $url_path .= 'index.html';
    $dir = getSiteDirectory($domain);
    $output_path = "$dir/$url_path";

    if (file_exists($output_path)) {
        echo "File already exists: $output_path\n";
        return $output_path;
    }

    $output_dir = dirname($output_path);
    if (!is_dir($output_dir)) mkdir($output_dir, 0777, true);

    atomic_file_put_contents($output_path, httpGet($url, $postfields, $headers));
    return $output_path;
}

function httpGet($url, $postfields=null, $headers=[]) {
    $domain = parse_url($url, PHP_URL_HOST);
    $scheme = parse_url($url, PHP_URL_SCHEME);
    $origin = "$scheme://$domain";

    static $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_BUFFERSIZE, 1 << 18);
    curl_setopt($ch, CURLOPT_MAX_RECV_SPEED_LARGE, 1 << 18);
    curl_setopt($ch, CURLOPT_LOW_SPEED_LIMIT, 10);
    curl_setopt($ch, CURLOPT_LOW_SPEED_TIME, 180);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, TIMEOUT);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    // curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    if (!empty($postfields)) {
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postfields);
    } else {
        curl_setopt($ch, CURLOPT_POSTFIELDS, null);
        curl_setopt($ch, CURLOPT_POST, 0);
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Host: $domain",
        "Origin: $origin",
        "Referer: $origin",
        'Client-IP: ' . random_ip(),
        'X-Forwarded-For: ' . random_ip(),
        "User-Agent: Mozilla/5.0 (X11; Ubuntu; Linux x86_64; rv:146.0) Gecko/20100101 Firefox/146.0",
        ...$headers
    ]);
    ProgressBar::showFor($ch);

    $response = curl_exec($ch);
    $http_status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    // Check for any errors
    if (curl_errno($ch)) {
        throw new DownloadException(curl_error($ch));
    }

    if ($http_status != 200) {
        throw new DownloadException($http_status);
    }

    return $response;
}

function searchAnnasArchive($q) {
    // $url = 'https://annas-archive.org/dyn/search_counts?' . http_build_query(['q' => $q]);
    $url = 'https://annas-archive.gl/dyn/search_counts?' . http_build_query(['q' => $q]);
    $response = httpGet($url);
    $decoded = json_decode($response);
    if (empty($response) || empty($decoded)) {
        throw new UnexpectedResponseException($response);
    }
    return $decoded;
}

function inAnnasArchive($isbn) {
    if (hasIsbn($isbn)) {
        return true;
    }

    $counts = searchAnnasArchive($isbn);
    $count = $counts->aarecords->value;
    if ($count < 0) {
        throw new UnexpectedResponseException($count);
    }
    return $count !== 0;
}

final class FileWriter {
    private \resource $fh;
    public int $size = 0;

    public function __construct(
        public readonly string $path
    ) {
        $output_dir = dirname($path);
        if (!is_dir($output_dir)) mkdir($output_dir, 0777, true);
        $fp = fopen($path, 'w');
        if ($fp === false) {
            throw new FileInputOutputException($path);
        }
        $this->fp = $fp;
    }

    public function __destruct() {
        fclose($this->fp);
    }

    public function write($curl, $data) {
        if ($this->size == 0 && str_starts_with($data, "\n")) {
            $data = substr($data, 1);
            $written = fwrite($this->fp, $data);
            $this->size += $written;
            return 1 + $written;
        }
        $written = fwrite($this->fp, $data);
        $this->size += $written;
        return $written;
    }
}

function mergeIsbns(...$parts) {
    $isbns = [];
    foreach ($parts as $part) {
        if (!is_array($part)) {
            $part = explode(',', $part);
            $part = array_map('trim', $part);
        }
        $isbns = array_merge($isbns, $part);
    }
    $isbns = array_map('cleanISBN', $isbns);
    $isbns = array_filter(array_unique($isbns));
    $isbns = array_filter($isbns, 'isValidISBN');
    return implode(', ', $isbns);
}

function mergeIsbnsArray(...$parts) {
    $isbns = [];
    foreach ($parts as $part) {
        if (!is_array($part)) {
            $part = explode(',', $part);
            $part = array_map('trim', $part);
        }
        $isbns = array_merge($isbns, $part);
    }
    $isbns = array_map('cleanISBN', $isbns);
    $isbns = array_filter(array_unique($isbns));
    $isbns = array_filter($isbns, 'isValidISBN');
    return $isbns;
}

function mergeMetadata(...$metadatas) {
    $result = [];
    foreach ($metadatas as $meta_in) {
        foreach ($meta_in as $key => $value) {
            if (!empty($value)) {
                if ($key === 'isbn') {
                    $result['isbn'] = mergeIsbns($result['isbn'] ?? [], $value);
                } else {
                    $result[$key] = $value;
                }
            }
        }
    }
    $result['authors'] = $result['author'] = $result['authors'] ?? $result['author'] ?? null;
    return $result;
}

function normalizeCase($str) {
    preg_match('~\b[A-Z]+\b~u', $str, $matches);
    foreach ($matches as $word) {
        $str = str_replace($word, ucfirst(strtolower($word)), $str);
    }
    return $str;
}

function escape_command($args) {
    return implode(' ', array_map('escapeshellarg', $args));
}

function parseIsbns($doc) {
    $allowedTypes = ['ISBN-10', 'ISBN-13', '02', '15'];

    $isbns = [];
    $prodids = $doc->getElementsByTagName('productidentifier');
    foreach ($prodids as $prodid) {
        $b221s = $prodid->getElementsByTagName('b221');
        $b244s = $prodid->getElementsByTagName('b244');

        $length = min($b221s->length, $b244s->length);
        for ($i = 0; $i < $length; $i++) {
            $types = explode(',', $b221s->item($i)->textContent);
            $values = explode(',', $b244s->item($i)->textContent);
            assert(count($types) === count($values));
            for ($j = 0; $j < count($types); $j++) {
                $type = $types[$j];
                $value = $values[$j];
                if (in_array($type, $allowedTypes)) {
                    $isbns[] = $value;
                }
            }
        }
    }
    return implode(', ', $isbns);
}

function parseOnix($path) {
    $fields = [
        "title" => "b203",
        "authors" => "b036",
        "keynames" => "b040",
        "langcode" => "b252",
        "edition" => "b057",
        // "pages" => "b061",
        "publisher" => "b081",
        "pubdate" => "b003",
    ];

    $languages = [
        'jpn' => 'Japanese',
        'jav' => 'Japanese', // Theoretically incorrect, but practically correct.
        'eng' => 'English',
        'por' => 'Portuguese',
        'spa' => 'Spanish',
        'ger' => 'German',
    ];

    $doc = new DOMDocument();
    $doc->load($path);

    $metadata = [];
    foreach ($fields as $key => $fieldid) {
        $nodes = $doc->getElementsByTagName($fieldid);
        $texts = [];
        foreach ($nodes as $node) {
            $texts[] = $node->textContent;
        }
        $metadata[$key] = implode(', ', $texts);
    }

    if (!empty($metadata['pubdate']) && preg_match('~^[0-9]{4}\b~', $metadata['pubdate'])) {
        $metadata['year'] = substr($metadata['pubdate'], 0, 4);
    }
    if (!empty($metadata['langcode'])) {
        $metadata['language'] = $languages[$metadata['langcode']];
    }
    $metadata['isbn'] = parseIsbns($doc);
    $metadata['onix'] = basename($path);

    if (empty($metadata['authors']) && !empty($metadata['keynames'])) {
        $metadata['authors'] = $metadata['keynames'];
    }
    return $metadata;
}

function guessLanguage($text) {
    $map = [
        'North American Spanish' => 'Spanish',
        'Spanish translation' => 'Spanish',
        'Spanish text' => 'Spanish',
        '(Hindi)' => 'Hindi',
        '(Bangla)' => 'Bengali',
        '(Odiya)' => 'Odia',
        'Malayalam Language' => 'Malayalam',
        'English Language' => 'English',
    ];
    foreach ($map as $key => $value) {
        if (str_contains($text, $key)) {
            return $value;
        }
    }
    if (defined('LANGUAGES')) {
        $languages = LANGUAGES;
    } else {
        $languages = ['en', 'es', 'pt', 'fr', 'pl', 'ja', 'hr', 'nl', 'lt', 'gu', 'ru', 'de'];
    }
    if (count($languages) === 1) {
        $code = $languages[0];
    } else {
        $detector = new LanguageDetector\LanguageDetector(null, $languages);
        // $detector = new LanguageDetector\LanguageDetector(null, ['en', 'hi']);
        $text = strip_tags(substr($text, 0, 20000));
        $code = $detector->evaluate($text)->getLanguage()->getCode();
    }
    try {
        $language = \Symfony\Component\Intl\Languages::getName($code);
    } catch (Exception $e) {
        var_dump($e);
        $language = null;
    }
    return $language;
}

function getLanguageCode($language) {
    $languages = \Symfony\Component\Intl\Languages::getAlpha3Names();
    $languages = array_flip($languages);
    $languages['Dutch'] = 'dut';
    return $languages[$language];
}

function fixMetadata($metadata) {
    if (is_array($metadata['authors'] ?? null)) {
        $imploded = implode('; ', $metadata['authors']);
        if (!str_contains($imploded, 'Array')) {
            $metadata['authors'] = $imploded;
        }
    }
    if (!empty($metadata['authors'])) {
        $metadata['title'] = preg_replace($A = '~^' . preg_quote($metadata['authors'], '~') . '\s*:\s*~', '', $metadata['title']);
        $metadata['name'] = preg_replace($A = '~^' . preg_quote($metadata['authors'], '~') . '\s*:\s*~', '', $metadata['name'] ?? $metadata['title']);
    }
    if (empty($metadata['language'])) {
        // $text = $metadata['title'] . "\n" . strip_tags($metadata['description_long']);
        $text = strip_tags($metadata['description_long']) . "\n" . strip_tags($metadata['description_long']);
        $metadata['language'] = guessLanguage($text);
        // echo "Guessed language " . $metadata['language'] . "\n";
    }
    // if (empty($metadata['scan'])) {
    //     $metadata['scan'] = '0';
    // }
    if (empty($metadata['edition']) && preg_match('~\(([0-9]+)[a-z]{2} edition\)~i', (string) $metadata['title'], $matches)) {
        $metadata['edition'] = $matches[1];
    }
    if (!empty($metadata['isbn'])) {
        $metadata['isbn'] = mergeIsbns($metadata['isbn']);
    }
    if (empty($metadata['description']) && !empty($metadata['description_short'])) {
        $metadata['description'] = $metadata['description_short'];
    }
    if (empty($metadata['description']) && !empty($metadata['description_long'])) {
        $metadata['description'] = $metadata['description_long'];
    }
    return $metadata;
}

function cleanISBN($isbn) {
    $isbn = str_replace('INK', '978', $isbn);
    return preg_replace('~[^0-9Xx]~', '', $isbn);
}

function fileToText($path) {
    $txt_path = replace_extension($path, 'txt');
    if (file_exists($txt_path)) {
        return file_get_contents($txt_path);
    }

    $gz_path = replace_extension($path, 'txt.gz');
    if (file_exists($gz_path)) {
        return gzdecode(file_get_contents($gz_path));
    }

    $extension = pathinfo($path, PATHINFO_EXTENSION);
    $function = $extension . 'ToText';  // pdfToText etc.
    if (function_exists($function)) {
        $text = $function($path);
        if (!file_exists($txt_path) && !file_exists($gz_path)) {
            atomic_file_put_contents($gz_path, gzencode($text));
        }
        return $text;
    }

    throw new InvalidArgumentException($path);
}

function azwCover($path) {
    return mobiCover($path);
}

function azwToText($path) {
    return mobiToText($path);
}

function azw3Cover($path) {
    return mobiCover($path);
}

function azw3ToText($path) {
    return mobiToText($path);
}

function litToText($path) {
    $txt_path = replace_extension($path, 'txt');
    $cmd = escape_command(['ebook-convert', $path, $txt_path]);
    exec($cmd);
    return file_get_contents($txt_path);
}

function fb2ToText($path) {
    return litToText($path);
}

function mobiCover($path) {
    $cmd = escape_command(['mobitool', '-c', $path]);
    $output = `$cmd`;
    if (!preg_match('~Saving cover to (.*)~', $output, $matches)) {
        return false;
    }
    return $matches[1];
}

function mobiToText($path) {
    $cmd = escape_command(['mobitool', $path]);
    return `$cmd`;
}

function targzToText($path) {
    if (!has_extension($path, 'tar.gz')) {
        return '';
    }

    $files = explode("\n", `tar -tzf "$path"`);
    $files = array_filter($files, function ($a) { return str_ends_with($a, '.txt'); });
    usort($files, function ($a, $b) {
        $am = preg_match('~(\d+).txt~', $a, $amatches);
        $bm = preg_match('~(\d+).txt~', $b, $bmatches);
        if ($am && $bm) {
            return ((int)$amatches[1]) <=> ((int)$bmatches[1]);
        }
        return $a <=> $b;
    });
    $text = '';
    for ($i = 0; $i < count($files); $i++) {
        if ($i <= 11 || $i == count($files) - 1) {
            $file = $files[$i];
            $text .= `tar -xzOf "$path" "$file"`;
        }
    }
    return $text;
}

function djvuToText($path) {
    if (!has_extension($path, 'djvu')) {
        return '';
    }

    $numpages = numberOfPages($path);

    $cmd = escape_command([
        'djvutxt', "--page=1-8,$numpages", $path
    ]);
    $text = `$cmd`;

    if (PERFORM_OCR && empty(grepIsbns($text))) {
        $subset_path = replace_extension($path, 'subset.djvu.tmp');
        $subset_text = replace_extension($path, 'subset.djvu.txt');

        $command = "ddjvu -format=pdf -page=1-11,$numpages '$path' '$subset_path'";
        passthru($command);

        $command = "ocrmypdf --jobs 2 -l 'eng' --output-type none --force-ocr --sidecar '$subset_text' '$subset_path' -";
        passthru($command);

        $text .= file_get_contents($subset_text);

        unlink($subset_text);
        unlink($subset_path);
    }

    $back = djvuBackCover($path);
    if ($back) {
        // Read any barcode on the back
        $cmd = escape_command([
            'ZXingReader', '-bytes', '-single', $back
        ]);
        $barcode = `$cmd`;
        if ($barcode) {
            $text .= "\n$barcode\n";
        }
        unlink($back);
    }

    return $text;
}

function cbzCover(string $cbzPath): string {
    $zip = new ZipArchive();
    if ($zip->open($cbzPath) !== true) {
        throw new Exception("Failed to open CBZ archive: $cbzPath");
    }

    // Get all image files from the archive
    $imageFiles = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        if (preg_match('/\.(jpg|jpeg|png|tiff|bmp|gif)$/i', $stat['name'])) {
            $imageFiles[] = $stat['name'];
        }
    }

    // Sort files by name (assuming they're in order)
    sort($imageFiles);

    // Extract and rename
    $cover = $imageFiles[0];
    $ext = pathinfo($cover, PATHINFO_EXTENSION);
    $cover_output = replace_extension($cbzPath, $ext);
    if (!file_exists($cover_output)) {
        $zip->extractTo(sys_get_temp_dir(), $cover);
        rename(sys_get_temp_dir() . "/$cover", $cover_output);
    }
    return $cover_output;
}

function cbzToText(string $cbzPath): string {
    $zip = new ZipArchive();
    if ($zip->open($cbzPath) !== true) {
        throw new Exception("Failed to open CBZ archive: $cbzPath");
    }

    // Get all image files from the archive
    $imageFiles = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        if (preg_match('/\.(jpg|jpeg|png|tiff|bmp|gif)$/i', $stat['name'])) {
            $imageFiles[] = $stat['name'];
        }
    }

    // Sort files by name (assuming they're in order)
    sort($imageFiles);

    $texts = [];
    $pagesToProcess = array_merge(
        array_slice($imageFiles, 0, 8), // First 8 pages
        [end($imageFiles)]              // Last page
    );

    // Process each page
    foreach ($pagesToProcess as $page) {
        $tempFile = tempnam(sys_get_temp_dir(), 'cbz_');
        $zip->extractTo(sys_get_temp_dir(), $page);
        $extractedFile = sys_get_temp_dir() . '/' . $page;

        if (!is_file($extractedFile)) {
            throw new Exception("Failed to extract page: $page");
        }

        // Run Tesseract OCR
        $cmd = escape_command([
            'tesseract',
            '--psm', '11',
            $extractedFile,
            '-'
        ]);

        $text = `$cmd`;
        $texts[] = $text;

        // Clean up
        unlink($extractedFile);
    }

    // Process the last page for barcode
    $lastPage = end($imageFiles);
    $tempFile = tempnam(sys_get_temp_dir(), 'cbz_');
    $zip->extractTo(sys_get_temp_dir(), $lastPage);

    // Find the extracted file
    $extractedFile = null;
    foreach (glob(sys_get_temp_dir() . '/*') as $file) {
        if (basename($file) === $lastPage) {
            $extractedFile = $file;
            break;
        }
    }

    if ($extractedFile) {
        // Run ZXingReader to scan barcode
        $cmd = escape_command([
            'ZXingReader',
            '-bytes',
            '-single',
            $extractedFile
        ]);

        $texts[] = `$cmd`;

        unlink($extractedFile);
    }

    // Clean up
    $zip->close();
    return implode("\n", $texts);
}

function fb2Cover($path) {
    $fb2cover = __DIR__ . '/fb2cover.py';
    $cmd = escape_command([$fb2cover, $path]);
    return trim(`$cmd`);
}

function has_extension($path, $ext) {
    return str_ends_with(strtolower($path), ".$ext");
}

function replace_extension($path, $ext) {
    $pos = strrpos($path, '.');
    if ($pos !== false) {
        $path = substr($path, 0, $pos);
    }
    return "$path.$ext";
}

function remove_extension($path) {
    $pos = strrpos($path, '.');
    if ($pos !== false) {
        $path = substr($path, 0, $pos);
    }
    return $path;
}

function pdfToText($path) {
    if (!has_extension($path, 'pdf')) {
        return '';
    }
    $text = '';

    $numPages = (int) numberOfPages($path);
    $first_page_count = $numPages > 0 ? min(11, $numPages) : 11;

    $cmd = escape_command([
        'pdftotext', '-q', '-f', '1', '-l', (string) $first_page_count, '-nodiag', $path, '-'
    ]);
    $text .= `$cmd`;

    if ($numPages > $first_page_count) {
        $cmd = escape_command([
            'pdftotext', '-q', '-f', (string) $numPages, '-l', (string) $numPages, '-nodiag', $path, '-'
        ]);
        $text .= `$cmd`;
    }

    if (PERFORM_OCR && empty(grepIsbns($text))) {
        $subset_path = replace_extension($path, 'subset.pdf.tmp');
        $subset_text = replace_extension($path, 'subset.pdf.txt');

        $cat_args = ["pdftk", $path, 'cat', "1-$first_page_count"];
        if ($numPages > $first_page_count) {
            $cat_args[] = (string) $numPages;
        }
        $cat_args[] = 'output';
        $cat_args[] = $subset_path;
        $command = escape_command($cat_args);
        passthru($command, $pdftk_return);

        if ($pdftk_return === 0 && is_file($subset_path)) {
            // $languages = 'eng+rus+ara';
            $languages = 'eng';
            $command = escape_command([
                "ocrmypdf", '--jobs', '2', '-l', $languages, '--output-type', 'none', '--force-ocr', '--sidecar', $subset_text, $subset_path, "-"
            ]);
            passthru($command);

            if (is_file($subset_text)) {
                $ocr_text = file_get_contents($subset_text);
                if ($ocr_text !== false) {
                    $text .= $ocr_text;
                }
                unlink($subset_text);
            }
            if (is_file($subset_path)) {
                unlink($subset_path);
            }
        }
    }

    $back = pdfBackCover($path);
    if ($back) {
        // Read any barcode on the back
        $cmd = escape_command([
            'ZXingReader', '-bytes', '-single', $back
        ]);
        $barcode = `$cmd`;
        if ($barcode) {
            $text .= "\n$barcode\n";
        }
        unlink($back);
    }

    return $text;
}

function epubToText($path) {
    if (!has_extension($path, 'epub')) {
        return '';
    }

    $container_txt = file_get_contents("zip://$path#META-INF/container.xml");
    if ($container_txt === false) {
        return false;
    }
    $rootfile_path = (string)(new SimpleXMLElement($container_txt))->rootfiles->rootfile['full-path'];
    $rootfile_txt = file_get_contents("zip://$path#$rootfile_path");
    if (empty($rootfile_txt)) return false;

    try {
        $rootfile_xml = new SimpleXMLElement($rootfile_txt);
        if (empty($rootfile_xml->manifest) || empty($rootfile_xml->manifest->item)) {
            $without_ns = preg_replace('~<(/?)[a-z]+:~', '<\1', $rootfile_txt);
            $rootfile_xml = new SimpleXMLElement($without_ns);
        }
    } catch (Exception $e) {
        var_dump($e);
        return '';
    }

    $items = [];
    foreach ($rootfile_xml->manifest->item as $item) {
        $items[(string)$item['id']] = dirname($rootfile_path) . '/' . urldecode($item['href']);
    }

    // Take first five and last three chapters
    $itemrefs = [];
    $count = count($rootfile_xml->spine->itemref ?? []);
    for ($i = 0; $i < $count; $i++) {
        if ($i < 5 || $i >= $count - 3) {
            $itemrefs[] = $rootfile_xml->spine->itemref[$i];
        }
    }

    $texts = [];
    foreach ($itemrefs as $itemref) {
        $idref = (string)$itemref['idref'];
        $item = $items[$idref];
        if (str_starts_with($item, './')) {
            $item = substr($item, 2);
        }
        $html = file_get_contents("zip://$path#$item");

        /*
        // OCR the first image in the epub
        if (empty($texts)) {
            $doc = parseHtml($html);
            $images = $doc->getElementsByTagName('img');
            if ($images->length) {
                $cover = $images[0]->getAttribute('src');
                if ($cover) {
                    $cover = getAbsoluteFilename(dirname($item) . '/' . $cover);
                    $extension = pathinfo($cover, PATHINFO_EXTENSION);
                    $cover_path = replace_extension($path, $extension);
                    $res = copy("zip://$path#$cover", $cover_path);
                    if ($res) {
                        $cmd = escape_command([
                            'tesseract', '--psm', '11', $cover_path, '-'
                        ]);
                        $texts[] = `$cmd`;
                    }
                }
            }
        }
        */
        
        $text = html_entity_decode(strip_tags($html));
        $texts[] = $text;
    }

    $texts[] = strip_tags($rootfile_xml->metadata->asXML());
    $text = implode("\n\n", $texts);
    return $text;
}

function epubCover($path) {
    if (!has_extension($path, 'epub')) {
        return false;
    }

    // Return existing image, if exists
    $exts = ['png', 'jpeg', 'jpg'];
    foreach ($exts as $ext) {
        $cover = replace_extension($path, $ext);
        if (is_file($cover)) {
            return $cover;
        }
    }

    // gnome-epub-thumbnailer
    $cover = replace_extension($path, 'png');
    passthru("gnome-epub-thumbnailer -s 500 '$path' '$cover'");
    if (filesize($cover)) {
        return $cover;
    }

    // Take first image from epub
    $container_txt = file_get_contents("zip://$path#META-INF/container.xml");
    if ($container_txt === false) {
        return false;
    }
    $rootfile_path = (string)(new SimpleXMLElement($container_txt))->rootfiles->rootfile['full-path'];
    $rootfile_txt = file_get_contents("zip://$path#$rootfile_path");
    $rootfile_xml = new SimpleXMLElement($rootfile_txt);
    $items = [];
    foreach ($rootfile_xml->manifest->item as $item) {
        $items[(string)$item['id']] = dirname($rootfile_path) . '/' . urldecode($item['href']);
    }

    // Take first chapter
    $idref = (string)$rootfile_xml->spine->itemref[0]['idref'];
    $item = $items[$idref];

    if (str_starts_with($item, './')) {
        $item = substr($item, 2);
    }
    $html = file_get_contents("zip://$path#$item");

    $doc = parseHtml($html);
    $images = $doc->getElementsByTagName('img');
    if ($images->length) {
        $cover = $images[0]->getAttribute('src');
        if ($cover) {
            $cover = getAbsoluteFilename(dirname($item) . '/' . $cover);
            $extension = pathinfo($cover, PATHINFO_EXTENSION);
            $cover_path = replace_extension($path, $extension);
            $res = copy("zip://$path#$cover", $cover_path);
            if ($res) {
                return $cover_path;
            }
        }
    }
    return false;
}

function fileCoverImage($path) {
    $extension = pathinfo($path, PATHINFO_EXTENSION);
    $function = $extension . 'Cover';  // pdfCover etc.
    if (function_exists($function)) {
        return $function($path);
    }
    return false;
}

function epubMetadata($path) {
    if (!has_extension($path, 'epub')) {
        throw new ValueError($path);
    }

    $container_txt = file_get_contents("zip://$path#META-INF/container.xml");
    $rootfile_path = (string)(new SimpleXMLElement($container_txt))->rootfiles->rootfile['full-path'];
    $rootfile_txt = file_get_contents("zip://$path#$rootfile_path");
    $rootfile_xml = new SimpleXMLElement($rootfile_txt);
    $dc_elems = $rootfile_xml->metadata->children('http://purl.org/dc/elements/1.1/');
    $metadata = (array)$dc_elems;
    if (!empty($metadata['creator'])) {
        $metadata['authors'] = $metadata['creator'];
    }
    if (isset($metadata['authors']) && is_array($metadata['authors'])) {
        $metadata['authors'] = implode('; ', $metadata['authors']);
    }
    if (isset($metadata['title']) && is_array($metadata['title'])) {
        $metadata['title'] = implode(' - ', $metadata['title']);
    }
    if (!empty($metadata['identifier'])) {
        $metadata['isbn'] = mergeIsbns($metadata['isbn'] ?? [], $metadata['identifier']);
    }

    while (is_array($metadata['language'])) {
        $metadata['language'] = $metadata['language'][0];
    }
    $languages = \Symfony\Component\Intl\Languages::getNames();
    $languageCode = trim(strtolower($metadata['language']));
    $language = $languages[$languageCode] ?? $languages[substr($languageCode, 0, 2)];
    $metadata['language'] = $language;

    return $metadata;
}

function getYearFromFile($path) {
    $txt = fileToText($path);
    if (preg_match_all('~(Copyright (© )?|&#169; |\n© )(20[012]\d)~i', $txt, $matches)) {
        return max($matches[3]);
    }
    if (preg_match_all('~&#x00A9; (20[012]\d) ~i', $txt, $matches)) {
        return max($matches[1]);
    }
    return null;
}

function fixCase($str) {
    if (strtoupper($str) === $str) {
        $str = mb_convert_case($str, MB_CASE_TITLE);
    }
    return $str;
}

function getPublisherFromFile($path) {
    $txt = fileToText($path);
    if (preg_match('~Copyright (© )?20[012]\d by (.*?),~i', $txt, $matches)) {
        return $matches[2];
    }
    if (preg_match('~Published by (.*?) [–-] 20[012]\d~', $txt, $matches)) {
        return $matches[1];
    }
    if (preg_match('~>&#x00A9; 20[012]\d (.*?)<~', $txt, $matches)) {
        return fixCase($matches[1]);
    }
    if (preg_match('~Copyright © 20[012]\d (.*?) Publishing~', $txt, $matches)) {
        return fixCase($matches[1]);
    }
    return null;
}

function cleanDoi($doi) {
    if (is_array($doi)) {
        $doi = reset($doi);
    }
    if (!is_string($doi) || trim($doi) === '') {
        return null;
    }
    if (preg_match('~10\.[0-9]{4,9}/\S+~i', $doi, $matches)) {
        return rtrim($matches[0], '.,;:)]}>');
    }
    return null;
}

function cleanIssns($issns) {
    if (empty($issns)) {
        return [];
    }
    if (!is_array($issns)) {
        $issns = preg_split('~\s*[,;]\s*~', (string) $issns);
    }
    $result = [];
    foreach ($issns as $issn) {
        if (preg_match('~[0-9]{4}-[0-9]{3}[0-9Xx]~', (string) $issn, $matches)) {
            $result[] = strtoupper($matches[0]);
        }
    }
    return array_values(array_unique($result));
}

function getDoiFromFile($path) {
    $txt = fileToText($path);
    // Ignore DOIs from the reference list; we want the document's own DOI.
    $parts = preg_split('~\n\s*(references|bibliography|works cited)\s*\n~i', $txt, 2);
    $txt = substr($parts[0] ?? $txt, 0, 20000);
    if (preg_match('~(?:https?://(?:dx\.)?doi\.org/|doi\s*[:=]\s*)(10\.[0-9]{4,9}/[^\s"<>]+)~i', $txt, $matches)) {
        return cleanDoi($matches[1]);
    }
    return null;
}

function getIssnFromFile($path) {
    $txt = substr(fileToText($path), 0, 30000);
    if (preg_match_all('~ISSN\s*[:.]?\s*(?:\([^)]*\)\s*)?([0-9]{4}-[0-9]{3}[0-9Xx])~i', $txt, $matches)) {
        return array_values(array_unique(array_map('strtoupper', $matches[1])));
    }
    return [];
}

function getJournalTitleFromIssn($issns) {
    static $cache = [];

    $issns = cleanIssns($issns);
    if (empty($issns)) {
        return null;
    }
    $issn = $issns[0];
    if (array_key_exists($issn, $cache)) {
        return $cache[$issn];
    }

    $title = null;
    try {
        $url = 'https://api.crossref.org/journals/' . urlencode($issn);
        $response = httpGet($url);
        $decoded = json_decode($response, true);
        $value = $decoded['message']['title'] ?? null;
        if (is_array($value)) {
            $value = reset($value);
        }
        if (is_string($value) && trim($value) !== '') {
            $title = trim($value);
        }
    } catch (Exception $e) {
        // Crossref is a best-effort enrichment; ignore failures.
    }

    $cache[$issn] = $title;
    return $title;
}

/**
 * Detects a complete journal issue from its cover/table-of-contents pages.
 * Requires a table of contents and an explicit volume/issue header so that
 * a single article with the same running header is not misclassified.
 */
function getJournalIssueMetadataFromFile($path, $text = null, $issns = null) {
    $pages = numberOfPages($path);
    if ($pages !== null && $pages < 24) {
        return null;
    }

    if ($text === null) {
        $text = fileToText($path);
    }
    $head = substr($text, 0, 30000);

    $has_toc = preg_match('~\bPARTICULAR\b~i', $head) && preg_match('~\bPAGE\s*NO\b~i', $head);
    if (!$has_toc) {
        return null;
    }

    if (!preg_match('~\bVol\.?\s*([0-9]+)\s*(?:Issue|No\.?)\s*([0-9]+)(?:\s*,\s*([A-Za-z]+))?\s*([12][0-9]{3})~i', $head, $matches)) {
        return null;
    }

    if ($issns === null) {
        $issns = getIssnFromFile($path);
    }
    $issns = cleanIssns($issns);
    $series = getJournalTitleFromIssn($issns);

    $volume = $matches[1];
    $issue = $matches[2];
    $month = $matches[3] ?? '';
    $year = $matches[4];

    $title = "Volume $volume, Issue $issue";
    if ($month !== '') {
        $title .= ", $month $year";
    } else {
        $title .= ", $year";
    }

    return [
        'document_type' => 'journal',
        'title' => $title,
        'series' => $series,
        'volume' => $volume,
        'issue' => $issue,
        'year' => $year,
        'issn' => $issns,
    ];
}

/**
 * Normalizes the many ways an LLM or metadata source may describe a document.
 */
function normalizeDocumentType($type) {
    if (is_array($type)) {
        $type = reset($type);
    }
    $type = strtolower(trim((string) $type));
    $type = trim(preg_replace('~[^a-z]+~', ' ', $type));
    if ($type === '') {
        return null;
    }
    if (preg_match('~\b(articles?|papers?|proceedings?|preprints?|peer review)\b~', $type)) {
        return 'article';
    }
    if (preg_match('~\bmagazine\b~', $type)) {
        return 'magazine';
    }
    if (preg_match('~\b(journal|periodical|serial|issue|volume)\b~', $type)) {
        return 'journal';
    }
    if (preg_match('~\b(book|ebook|monograph|chapter)\b~', $type)) {
        return 'book';
    }
    if (preg_match('~\b(presentation|report|form|datasheet|balance sheet|spreadsheet|other)\b~', $type)) {
        return 'other';
    }
    return $type;
}

function isArticleDocumentType($type) {
    $type = normalizeDocumentType($type);
    return in_array($type, ['article', 'journal', 'magazine'], true);
}

function isArticleMetadata($metadata) {
    $type = normalizeDocumentType($metadata['document_type'] ?? $metadata['content_type'] ?? null);
    if ($type) {
        return isArticleDocumentType($type);
    }
    // A DOI is a very strong signal that this is an article.
    return !empty($metadata['doi']);
}

function ebook_polish($epub) {
    assert(str_ends_with($epub, ".epub"));
    $orig = str_replace('.epub', '_orig.epub', $epub);
    rename($epub, $orig);
    $cmd = escape_command([
        'ebook-polish', 
        '--compress-images',
        // '--subset-fonts',
        $orig,
        $epub,
    ]);
    echo "Polishing " . basename($epub) . "...\n";
    passthru($cmd, $return);
    return $return === 0;
}

function crack_epub($epub_enc_path) {
    assert(str_contains($epub_enc_path, '_enc'));
    $plain_path = str_replace('_enc', '', $epub_enc_path);
    if (file_exists($plain_path)) {
        echo "File already exists: $plain_path\n";
        return $plain_path;
    }

    $bkcrack = 'bkcrack';
    $cmd = escape_command([$bkcrack, '-C', $epub_enc_path, '-c', 'mimetype', '-P', 'plain.zip', '-p', 'mimetype']);
    echo "$cmd\n";
    $keys = system($cmd, $result);
    $keys = explode(' ', $keys);
    if ($result !== 0 || count($keys) != 3) {
        throw new DecryptException($cmd);
    }

    $cmd = escape_command([$bkcrack, '-C', $epub_enc_path, '-k', ...$keys, '-D', $plain_path]);
    echo "$cmd\n";
    passthru($cmd, $result);
    if ($result !== 0 || !file_exists($plain_path)) {
        throw new DecryptException($cmd);
    }

    return $plain_path;

}

function pdf2djvu($pdfpath) {
    $djvupath = replace_extension($pdfpath, 'djvu');
    $cmd = "pdf2djvu -o $djvupath $pdfpath";
    system($cmd, $result);
    if ($result !== 0 || !file_exists($djvupath)) {
        throw new UnexpectedResponseException($cmd);
    }
    return $djvupath;
}

function filesize_mib($path) {
    $bytes = filesize($path);
    return round($bytes / 1048576);
}

function reduce_file_size($path) {
    if (str_ends_with($path, '.epub')) {
        $command = escape_command(['./reduce_epub_size.sh', $path]);
    } else if (has_extension($path, 'pdf')) {
        if (file_exists("$path.orig.pdf")) {
            echo "Looks already shrunk!\n";
            return true;
        } else {
            copy($path, "$path.orig.pdf");
            $command = escape_command(['./shrinkpdf.sh', '-r', '100', '-o', $path, "$path.orig.pdf"]);
        }
    }
    else {
        return false;
    }

    $filename = basename($path);
    $oldsize = filesize_mib($path);
    echo "Shrinking $filename from $oldsize MiB...\n";
    passthru($command, $exit_code);
    @unlink("$path.orig.pdf");
    clearstatcache(false, $path);
    $newsize = filesize_mib($path);
    echo "Shrunk $filename from $oldsize to $newsize MiB\n";
    return $exit_code === 0;
}

function asciiCleanup($title) {
    if (is_array($title)) {
        $title = implode('; ', $title);
    }
    $title = trim($title);
    $title = iconv('UTF-8', 'ASCII//TRANSLIT', $title);
    $title = preg_replace('~[^():,.0-9A-Za-z -]+~', '', $title);
    return $title;
}

/**
 * Cleans a string to make it safe for use as a filename across Linux, Windows, and macOS.
 *
 * @param string $filename The input string to clean.
 * @param string $replacement The character to replace forbidden characters with.
 * @return string The sanitized filename.
 */
function filenameCleanup($filename, string $replacement = ''): string {
    if (is_array($filename)) {
        $filename = implode('; ', $filename);
    }

    // 1. Handle Invalid UTF-8 sequences safely
    // This prevents preg_replace from returning null on broken input
    $filename = mb_convert_encoding($filename, 'UTF-8', 'UTF-8');

    // 2. Remove Control Characters (0-31 and 127)
    // Using hex range to avoid encoding issues in the script itself
    $filename = preg_replace('/[\x00-\x1F\x7F]/u', $replacement, $filename);

    // 3. Remove Forbidden Characters (Windows/Linux/macOS)
    // < > " / \ | ? *
    $filename = preg_replace('/[<>"\/\\\\|?*]/u', $replacement, $filename);

    // 4. Windows: Filenames cannot end in a space or a dot
    $filename = rtrim($filename, ' .');

    // 5. Reserved Names (Windows & Linux)
    // Check for CON, PRN, AUX, NUL, COM1-9, LPT1-9 and current/parent dir (.) (..)
    $reservedPattern = '/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9]|\.|\.\.)$/i';

    // Check if the base name (without extension) matches a reserved name
    $pathInfo = pathinfo($filename);
    if (preg_match($reservedPattern, $pathInfo['filename'])) {
        $filename = $replacement . $filename;
    }

    return $filename;
}

function grepIsbns($txt) {
    $isbns = [];
    if (preg_match_all('~(9[ –-]?7[ –-]?[89][ –-]?[0-9 –-]{10,20})~i', $txt, $matches)) {
        $isbns = mergeIsbnsArray($isbns, $matches[1]);
    }
    if (preg_match_all('~ISBN(.?1[03]|\D{0,15})?:?\s*(9(?:\D{0,4}[0-9X]){12}|\d(?:\D{0,4}[0-9X]){9})~i', $txt, $matches)) {
        $isbns = mergeIsbnsArray($isbns, $matches[2]);
    }
    if (preg_match_all('~DOI: 10.[1-9][0-9.]{3,10}/(\d{10,13})~i', $txt, $matches)) {
        $isbns = mergeIsbnsArray($isbns, $matches[1]);
    }
    if (preg_match_all('~[/ ]([0-9]{9}[0-9Xx]) ~i', $txt, $matches)) {
        $isbns = mergeIsbnsArray($isbns, $matches[1]);
    }
    return $isbns;
}

function hasAnyIsbn($isbns) {
    foreach ($isbns as $isbn) {
        if (zlibHasIsbn($isbn) || inAnnasArchive($isbn)) {
            return true;
        }
    }
    return false;
}

function zlibHasIsbn($isbn) {
    $db = new mysqli('localhost', 'carobo', null, 'allthethings');
    $q = "SELECT * FROM zlib_isbn WHERE isbn='$isbn' LIMIT 1";
    $res = $db->query($q);
    $result = $res->fetch_all();
    return !empty($result);
}

function hasMD5($md5_hex) {
    $md5_bin = hex2bin($md5_hex);
    return binarySearch('md5.bin', $md5_bin, 16, 16);
}

function hasIsbn($isbn) {
    return binarySearch('aa_isbns.txt', $isbn, 14, 13);
}

function isRequested($isbn) {
    if (!file_exists('libgen_requested.txt')) libgenGetRequestedBooks();
    return binarySearch('libgen_requested.txt', $isbn, 14, 13) || binarySearch('zlib_requested.txt', $isbn, 14, 13);
}

function binarySearch($binfile, $isbn, $chunk_size, $match_size) {
    $size = filesize($binfile);
    $count = $size / $chunk_size;

    $lower = 0;
    $upper = $count;

    $idx = (int)($count / 2);

    $fp = fopen($binfile, "r");
    while (true) {
        fseek($fp, $idx * $chunk_size);
        $candidate = fread($fp, $match_size);
        $cmp = strcmp($candidate, $isbn);
        if ($cmp === 0) {
            return true;
        }
        if ($lower === $upper) {
            return false;
        }
        if ($cmp < 0) {
            // $candidate < $isbn
            $lower = $idx + 1;
        }
        if ($cmp > 0) {
            // $candidate > $isbn
            $upper = $idx;
        }
        $idx = (int)($lower + ($upper - $lower) / 2);
    }
}

function isValidISBN(string $isbn) {
    if (empty($isbn)) return false;
    return isValidISBN13($isbn) || isValidISBN10($isbn);
}

function isValidISBN10(string $isbn): bool {
    $isbn = preg_replace('/[ -]/', '', $isbn);

    if (strlen($isbn) !== 10) {
        return false;
    }
    if (!preg_match('~^[0-9]{9}[0-9X]$~', $isbn)) {
        return false;
    }

    $weightedSum = 0;

    // 3. Loop through the 10 characters.
    for ($i = 0; $i < 10; $i++) {
        $char = $isbn[$i];
        $weight = 10 - $i;

        // Determine the numerical value of the digit/character.
        if (ctype_digit($char)) {
            // Digits 0-9 have their face value.
            $digitValue = (int)$char;
        } elseif ($i === 9 && $char === 'X') {
            // The check digit (last position, i=9) can be 'X', which represents 10.
            $digitValue = 10;
        } else {
            // Any other non-digit character (or 'X' in a non-check-digit position) is invalid.
            return false;
        }

        // 4. Calculate the weighted sum.
        $weightedSum += $digitValue * $weight;
    }

    // 5. The ISBN-10 is valid if the total weighted sum is divisible by 11.
    // This handles the case where the remainder (11 - (sum mod 11)) would be 11,
    // as 11 mod 11 is 0.
    return ($weightedSum % 11 === 0);
}

function isValidISBN13(string $isbn): bool {
    // 1. Clean the ISBN string: remove hyphens, spaces, and ensure it's only digits.
    $isbn = preg_replace('/[ -]/', '', $isbn);

    // 2. Basic length check. An ISBN-13 must be exactly 13 digits long.
    if (strlen($isbn) !== 13 || !ctype_digit($isbn)) {
        return false;
    }

    if (!str_starts_with($isbn, '9')) return false;
    if ($isbn === '9780000000002') return false;

    $sum = 0;

    // 3. Loop through the first 12 digits (index 0 to 11).
    for ($i = 0; $i < 12; $i++) {
        // Get the current digit and convert it to an integer.
        $digit = (int)$isbn[$i];

        // 4. Apply the alternating weights (1 and 3).
        // Odd-indexed positions (0, 2, 4, ...) get weight 1.
        // Even-indexed positions (1, 3, 5, ...) get weight 3.
        if ($i % 2 === 0) {
            $sum += $digit * 1;
        } else {
            $sum += $digit * 3;
        }
    }

    // 5. Add the 13th digit (the check digit at index 12).
    $check_digit = (int)$isbn[12];
    $sum += $check_digit;

    // 6. The ISBN is valid if the total sum is divisible by 10.
    return ($sum % 10 === 0);
}

function parseHtml($formHtml) {
    $old = error_reporting(E_ERROR | E_PARSE);
    $formDoc = \DOM\HTMLDocument::createFromString($formHtml, 0, 'UTF-8');
    error_reporting($old);
    return $formDoc;
}

function getFormValues($formHtml) {
    if (empty($formHtml)) {
        throw new UnexpectedResponseException("empty form html");
    }
    // echo $formHtml;

    $formData = ['scan' => ''];
    $formDoc = parseHtml($formHtml);
    $inputs = $formDoc->getElementsByTagName('input');
    foreach ($inputs as $input) {
        $key = $input->getAttribute('name');
        $value = $input->getAttribute('value');
        $formData[$key] = $value;
        if (str_ends_with($key, '[]')) {
            $formData[str_replace('[]', '', $key)][] = $value;
        }
    }
    $textareas = $formDoc->getElementsByTagName('textarea');
    foreach ($textareas as $textarea) {
        $key = $textarea->getAttribute('name');
        $value = $textarea->textContent;
        $formData[$key] = $value;
    }
    if (preg_match('~selected: \[{"text":"[^"]*","value":"([^"]*)"}\]~', $formHtml, $matches)) {
        $formData['language'] = $matches[1];
    }
    if (empty($formData)) {
        var_dump($formHtml);
        throw new UnexpectedResponseException("empty form");
    }
    return $formData;
}

function numberOfPages($path) {
    static $cache = [];

    if (array_key_exists($path, $cache)) {
        return $cache[$path];
    }

    if (has_extension($path, 'pdf')) {
        $pages = trim(`qpdf --show-npages "$path"`);
        $cache[$path] = $pages;
        return $pages;
    }
    if (has_extension($path, 'tar.gz')) {
        $files = explode("\n", `tar -tzf "$path"`);
        return count($files);
    }
    if (has_extension($path, 'djvu')) {
        $pages = trim(`djvused -e n "$path"`);
        $cache[$path] = $pages;
        return $pages;
    }
    return null;
}

function recursive_glob($dir, $patterns) {
    if (!is_array($patterns)) {
        $patterns = [$patterns];
    }

    $stack = [$dir];

    while (!empty($stack)) {
        $currentDir = array_pop($stack);

        try {
            $files = scandir($currentDir, SCANDIR_SORT_NONE);
        } catch (Exception $e) {
            continue; // Skip directories we can't access
        }

        shuffle($files);

        foreach ($files as $file) {
            if ($file[0] === '.') {
                continue;
            }

            $path = $currentDir . DIRECTORY_SEPARATOR . $file;

            if (is_dir($path)) {
                $stack[] = $path; // Add directory to stack for later processing
            } else {
                // Check if file matches any pattern
                foreach ($patterns as $pattern) {
                    if (fnmatch($pattern, $file)) {
                        yield $path;
                        break; // No need to check other patterns if one matches
                    }
                }
            }
        }
    }
}

function readcsvs($dir) {
    $csvs = recursive_glob($dir, '*.csv');
    $rows_by_isbn13 = [];
    foreach ($csvs as $csv_path) {
        $fp = fopen($csv_path, 'r');
        $keys = fgetcsv($fp);
        if ($keys === false) continue;
        $keys = array_map('strtolower', $keys);
        $ncols = count($keys);
        while ($row = fgetcsv($fp)) {
            $keyed = [];
            for ($i = 0; $i < $ncols; $i++) {
                $keyed[$keys[$i]] = fixEncoding($row[$i] ?? null);
            }
            if (!empty($keyed['isbn13'])) {
                $rows_by_isbn13[$keyed['isbn13']] = $keyed;
            }
        }
    }
    return $rows_by_isbn13;
}

function readonixxmls($dir) {
    $xml_paths = recursive_glob($dir, '*.xml');
    $all_metadata = [];
    foreach ($xml_paths as $path) {
        $xml = simplexml_load_file($path);
        $isbns = [];
        foreach ($xml->Product->ProductIdentifier as $pid) {
            if (isValidISBN($pid->IDValue)) {
                $isbns[] = (string) $pid->IDValue;
            }
        }
        $title = (string) $xml->Product->Title->TitleText;
        $authors = [];
        foreach ($xml->Product->Contributor as $c) {
            $authors[] = (string) $c->PersonName;
        }
        $langcode = (string) $xml->Product->Language->LanguageCode;
        $publisher = (string) $xml->Product->Publisher->PublisherName;
        $year = (string) $xml->Product->CopyrightYear;
        $languages = \Symfony\Component\Intl\Languages::getAlpha3Names();

        $metadata = [
            'title' => $title,
            'authors' => implode('; ', $authors),
            'publisher' => $publisher,
            'year' => $year,
            'language' => $languages[$langcode],
            'isbn' => $isbns,
        ];

        foreach ($isbns as $isbn) {
            $all_metadata[$isbn] = $metadata;
        }
    }
    return $all_metadata;
}

function fixEncoding($str) {
    if (empty($str)) return $str;
    if (!mb_check_encoding($str, 'UTF-8')) {
        $str = iconv('ISO-8859-1', 'UTF-8', $str);
    }
    return $str;
}

function pdfCover($path) {
    $page1 = dirname($path) . "/pages/1.jpg";
    if (file_exists($page1)) return $page1;
    
    if (!has_extension($path, 'pdf')) {
        throw new ValueError($path);
    }

    $path_without_ext = substr($path, 0, -4) . ".front";
    $png_path = "$path_without_ext.png";

    if (!file_exists($png_path)) {
        $cmd = escape_command([
            'pdftoppm', '-q', '-singlefile', '-cropbox', '-r', '80', '-png', $path, $path_without_ext
        ]);
        passthru($cmd);
    }

    return $png_path;
}

function pdfBackCover($path) {
    if (!has_extension($path, 'pdf')) {
        throw new ValueError($path);
    }

    $pages = numberOfPages($path);
    if (empty($pages)) {
        return null;
    }

    $lastpage = dirname($path) . "/pages/$pages.jpg";
    if (file_exists($lastpage)) return $lastpage;

    $path_without_ext = substr($path, 0, -4) . ".back";
    $png_path = "$path_without_ext.png";

    if (!file_exists($png_path)) {
        $cmd = escape_command([
            'pdftoppm', '-q', '-singlefile', '-cropbox', '-r', '80', '-png', '-f', $pages, '-l', $pages, $path, $path_without_ext
        ]);
        passthru($cmd);
    }

    return $png_path;
}

function djvuBackCover($path) {
    if (!has_extension($path, 'djvu')) {
        throw new ValueError($path);
    }

    $pages = numberOfPages($path);
    if (empty($pages)) {
        return null;
    }

    $ppm_path = replace_extension($path, 'back.ppm');

    if (!file_exists($ppm_path)) {
        $cmd = escape_command([
            'ddjvu', '-format=ppm', "-page=$pages", $path, $ppm_path
        ]);
        passthru($cmd);
    }

    return $ppm_path;
}

// from https://stackoverflow.com/a/39796579
function getAbsoluteFilename($filename) {
    $path = [];
    foreach(explode('/', $filename) as $part) {
        // ignore parts that have no value
        if (empty($part) || $part === '.') continue;

        if ($part !== '..') {
            // cool, we found a new part
            array_push($path, $part);
        }
        else if (count($path) > 0) {
            // going back up? sure
            array_pop($path);
        } else {
            // now, here we don't like
            throw new \Exception('Climbing above the root is not permitted.');
        }
    }
    return join('/', $path);
}

function isLegible($txt) {
    if (empty($txt)) {
        return false;
    }

    $isAscii = [
        false => 0,
        true => 1,
    ];
    $mocking = [
        false => 1,
        true => 0,
    ];

    $prev = '';
    for ($i = 0; $i < strlen($txt); $i++) {
        $char = $txt[$i];
        $ord = ord($char);
        $al = $char == "\n" || ($ord >= 32 && $ord <= 127);
        $isAscii[$al] += 1;
        if (ctype_lower($prev)) {
            $mocking[ctype_upper($char)] += 1;
        }
        $prev = $char;
    }
    $asciiRatio = ($isAscii[false] / $isAscii[true]);
    $mockingRatio = ($mocking[true] / $mocking[false]);
    $ratio = $asciiRatio * $mockingRatio;
    return $ratio < 0.004;
}

function convertISBN10toISBN13(string $isbn10): string|false {
    // 1. Clean the ISBN-10 string (remove hyphens/spaces).
    $cleanedIsbn10 = preg_replace('/[ -]/', '', $isbn10);

    // 2. Initial length check.
    if (strlen($cleanedIsbn10) !== 10) {
        return false;
    }

    // 3. Strip the ISBN-10 check digit (the last character).
    // This gives us the first 9 digits of the identifier portion.
    $isbn9 = substr($cleanedIsbn10, 0, 9);

    // 4. Prepend "978" to create the 12-digit prefix.
    $isbn12 = "978" . $isbn9;

    $sum = 0;

    // 5. Calculate the weighted sum of the 12 digits (weights 1, 3, 1, 3, ...).
    for ($i = 0; $i < 12; $i++) {
        $digit = (int)$isbn12[$i];

        // Weight is 1 for odd positions (0, 2, 4, ...) and 3 for even positions (1, 3, 5, ...).
        $weight = ($i % 2 === 0) ? 1 : 3;
        $sum += $digit * $weight;
    }

    // 6. Calculate the check digit (d13).
    // The check digit is calculated as 10 minus the remainder of the sum divided by 10.
    // The second modulo 10 handles the case where the remainder is 0, resulting in a check digit of 0.
    $remainder = $sum % 10;
    $checkDigit = (10 - $remainder) % 10;

    // 7. Append the check digit.
    return $isbn12 . $checkDigit;
}

function atomic_file_put_contents($path, $data) {
    $tmp_path = replace_extension($path, 'tmp');
    $res = file_put_contents($tmp_path, $data);
    if ($res === false) {
        return file_put_contents($path, $data);
    }
    return rename($tmp_path, $path);
}

function isValidFile($path) {
    $return_var = null;
    $output = null;

    if (!is_file($path)) {
        return false;
    }

    if (has_extension($path, 'txt')) {
        return (bool) filesize($path);
    }
    if (has_extension($path, 'pdf')) {
        exec(escape_command(['pdfinfo', $path]), $output, $return_var);
        return $return_var == 0;
    }
    if (has_extension($path, 'epub')) {
        exec(escape_command(['unzip', '-l', $path, 'META-INF/container.xml']), $output, $return_var);
        return $return_var == 0;
    }
    if (has_extension($path, 'djvu')) {
        exec(escape_command(['djvutxt', '--page=1', $path]), $output, $return_var);
        return $return_var == 0;
    }
    if (has_extension($path, 'mobi') || has_extension($path, 'azw') || has_extension($path, 'azw3')) {
        exec(escape_command(['mobitool', $path]), $output, $return_var);
        return $return_var == 0;
    }
    if (has_extension($path, 'lit')) {
        exec(escape_command(['file', '-bi', $path]), $output, $return_var);
        return str_starts_with($output[0], 'application/x-ms-reader');
    }
    if (has_extension($path, 'cbz')) {
        exec(escape_command(['unzip', '-l', $path]), $output, $return_var);
        return $return_var == 0;
    }
    throw new InvalidArgumentException($path);
}

function createFtpFileName($path, $metadata) {
    $identifier = $metadata['isbn'] ?? '';
    if (empty($identifier) && !empty($metadata['doi'])) {
        $identifier = $metadata['doi'];
    }
    if (empty($identifier) && !empty($metadata['issn'])) {
        $identifier = $metadata['issn'];
    }
    return createFileName(
        $metadata['id'] ?? null,
        $identifier,
        $metadata['title'],
        $metadata['authors'],
        $path
    );
}

function createFileName($id, $isbn, $title, $author, $extension) {
    if (str_contains($extension, '.')) {
        $extension = pathinfo($extension, PATHINFO_EXTENSION);
    }

    if (is_array($isbn)) {
        $isbn = implode(', ', $isbn);
    }

    $random = base_convert(random_int(0, 1296), 10, 36);
    $isbn = str_replace('-', '', $isbn);
    $isbn = filenameCleanup($isbn);
    $title = filenameCleanup($title ?? '');
    $author = filenameCleanup($author ?? '');
    $newtitle = "$random $id $isbn $title - $author";
    if (empty($author) || strlen($newtitle) >= 240) {
        $newtitle = "$random $id $isbn $title";
    }
    $newtitle = trim(substr($newtitle, 0, 240));
    return $newtitle . ".$extension";
}

function cleanupSearchQuery($title) {
    $title = html_entity_decode($title, ENT_QUOTES | ENT_HTML5);
    $title = preg_replace('~\([^)]*\)~i', ' ', $title);
    $title = preg_replace('~\be.?book\b~i', ' ', $title);
    $title = preg_replace('~\bedition\b~i', ' ', $title);
    $title = preg_replace('~\bvolume\b~i', ' ', $title);
    $title = preg_replace('~\bversion\b~i', ' ', $title);
    $title = preg_replace('~\bupdated\b~i', ' ', $title);
    $title = preg_replace('~\bspecial\b~i', ' ', $title);
    $title = preg_replace('~\brevised\b~i', ' ', $title);
    $title = preg_replace('~\bupgraded\b~i', ' ', $title);
    $title = preg_replace('~\b(unknown|unbekannt)\b~i', ' ', $title);
    $title = preg_replace('~\b(first|second|third|fourth|fifth|sixth|seventh|eighth|ninth|tenth|eleventh|twelfth|thirteenth|fourteenth|fifteenth|sixteenth|seventeenth|eighteenth|ninteenth|twentieth|twenty|thirtieth|thirty|fortieth|forty|fiftieth|fifty)\b~i', ' ', $title);
    $title = preg_replace('~\b原著.*$~iu', ' ', $title);
    $title = preg_replace('~\bbuku\b~i', ' ', $title);
    $title = preg_replace('~\bO\'\w+\b~i', ' ', $title); // O'Connell
    $title = preg_replace('~\b[0-9A-Z]+\b~u', ' ', $title);
    $title = preg_replace('~\W~u', ' ', $title);
    $title = preg_replace('~\b.{1,3}\b~u', ' ', $title);
    return trim($title);
}

function chooseFormatToDownload($formats) {
    $formats = array_map('strtolower', $formats);
    $to_download = [];
    $allowed_formats = ['epub', 'pdf', 'djvu', 'djv', 'mobi', 'txt', 'fb2', 'lit', 'rtf', 'azw', 'azw3', 'cbz'];
    foreach ($allowed_formats as $f) {
        if (in_array($f, $formats)) {
            return $f;
        }
    }
    return null;
}

function hasBookExtension($path) {
    $allowed_formats = ['epub', 'pdf', 'djvu', 'djv', 'mobi', 'txt', 'fb2', 'lit', 'rtf', 'azw', 'azw3', 'cbz'];
    foreach ($allowed_formats as $ext) {
        if (has_extension($path, $ext)) {
            return true;
        }
    }
    return false;
}

function getIsbnFromFile($path) {
    $isbns = grepIsbns($path);

    $txt = fileToText($path);
    $isbns = mergeIsbnsArray($isbns, grepIsbns($txt));

    if (count($isbns) > 5) {
        if (function_exists('ollamaIsbns')) {
            echo "Found " . count($isbns) . " ISBNs, asking LLM for ISBNs... ";
            $isbns = ollamaIsbns($path) ?? [];
            $isbns = array_map('cleanISBN', $isbns);
            echo count($isbns) . " ISBNs.\n";
        } else {
            echo "Found " . count($isbns) . " ISBNs, not using them.\n";
            return [];
        }
    }
    return $isbns;
}

function getSiteDirectory($targetsite) {
    $dir = 'downloads/' . $targetsite;
    if (!is_dir($dir)) mkdir($dir, 0777, true);
    return $dir;
}
