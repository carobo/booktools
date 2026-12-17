<?php

$_zlibSessionData = [
    'cookies' => [],
];

function existsInZlib($query, $content_type = 'book') {
    $zlibHost = ZLIB_HOST;

    if (is_string($query)) {
        $query = [$query];
    }
    foreach ($query as $q) {
        $result = zlibHttpRequest("https://$zlibHost/s/$q?e=1&selected_content_types%5B%5D=$content_type");
        $label = $content_type === 'article' ? 'Articles' : 'Books';
        if (preg_match('~' . $label . '&nbsp;\(([0-9]+)\)~', $result, $matches)) {
            if ($matches[1] > 0) {
                return true;
            }
        }
    }
    return false;
}

function requestedInZlib($query) {
    $zlibHost = ZLIB_HOST;

    $result = zlibHttpRequest("https://$zlibHost/requests?s=" . urlencode($query));
    if (str_contains($result, 'No books have been requested')) {
        return false;
    }
    if (str_contains($result, 'request-peoples')) {
        return true;
    }
    throw new UnexpectedResponseException($result);
}

function zlibFtpCollection($id)
{
    $zlibHost = ZLIB_HOST;
    $url = "https://$zlibHost/papi/uploader/collection/$id/files";

    $files       = [];
    $page        = 1;
    $totalPages  = 1;          // will be overwritten by the first response

    while ($page <= $totalPages) {
        // Payload for this page
        $payload = [
            'page'   => $page,
            'path'   => '',
            'status' => '',
        ];

        // Make the request (POST with JSON body)
        $response = zlibHttpRequest(
            $url,
            json_encode($payload),
            ["Content-Type: application/json"]
        );

        // Decode the JSON payload
        $resdata = json_decode($response, false);
        if ($resdata === null) {
            // Optional: log the error or throw an exception
            throw new UnexpectedResponseException($response);
        }

        // Merge the files returned by this page
        if (!empty($resdata->files)) {
            $files = array_merge($files, $resdata->files);
        }

        // Update paging info for the next loop iteration
        $totalPages = $resdata->pagination->pagesTotal ?? 1;
        $page++;
    }

    return $files;
}

function zlibContentType($metadata) {
    return isArticleMetadata($metadata) ? 'article' : 'book';
}

/**
 * Many periodicals (magazines, journals, newspapers) do not have a personal
 * author. zlib requires one, so fall back to the publisher, e.g.
 * "The Wall Street Journal" -> "Dow Jones & Company, Inc.".
 */
function zlibAuthor($metadata, $book = null) {
    $author = $metadata['authors'] ?? $metadata['author'] ?? null;
    if (!empty($author)) {
        return $author;
    }
    $publisher = $metadata['publisher'] ?? null;
    if (empty($publisher) && is_object($book)) {
        $publisher = $book->publisher ?? null;
    }
    return $publisher;
}

function zlibFtpUrl($metadata) {
    if (zlibContentType($metadata) === 'article') {
        if (defined('ZLIB_FTP_URL_ARTICLES') && ZLIB_FTP_URL_ARTICLES) {
            return ZLIB_FTP_URL_ARTICLES;
        }
        throw new UploadException("no article FTP bucket configured (ZLIB_FTP_URL_ARTICLES)");
    }
    return ZLIB_FTP_URL;
}

function zlibConfirm($book, $metadata = [])
{
    $zlibHost = ZLIB_HOST;
    $id  = $book->id;
    $url = "https://$zlibHost/papi/book-temporary/{$id}/confirm";

    $postfields = [
        'content_type' => zlibContentType($metadata),
    ];

    return zlibHttpRequest($url, $postfields);
}


function zlibUploadCover($path, $book)
{
    $zlibHost = ZLIB_HOST;

    // Only PDF files may be turned into a PNG cover.
    if (!str_ends_with($path, '.pdf')) {
        return false;
    }

    // Generate a PNG from the PDF’s first page.
    $png_path = pdfCover($path);

    // Build the request payload.
    $id  = $book->id;
    $url = "https://$zlibHost/papi/book-temporary/{$id}/cover";
    $data = [
        'cover' => new CURLFile($png_path)   // multipart upload
    ];

    // Delegate the cURL call to the helper.
    // zlibHttpRequest will attach the common headers (Host, Cookie, …).
    $response = zlibHttpRequest($url, $data);

    // You could inspect `$response` here if you need to know the
    // success/failure status returned by the API.  For now we keep
    // the original behaviour and just return `true`.
    return true;
}

function zlibSetMetadata($book, $metadata)
{
    $zlibHost = ZLIB_HOST;
    $content_type = zlibContentType($metadata);

    /* ------------------------------------------------------------------
     * 1  Build the form payload
     * ------------------------------------------------------------------ */
    $form = [
        'title'       => '',
        'author'      => '',
        'language'    => '',
        'publisher'   => '',
        'series'      => '',
        'volume'      => '',
        'edition'     => '',
        'year'        => '',
        'pages'       => '',
        'description' => '',
    ];

    /* Keep values from `$metadata` if present, otherwise fall back to the
       original book data. */
    foreach ($form as $key => $default) {
        $form[$key] = $metadata[$key] ?? $book->{$key};
    }

    /* Identifiers. Books use ISBN/ASIN/ISSN, articles use a DOI. */
    $identifiers = mergeIsbnsArray($metadata['isbn']);
    $doi = cleanDoi($metadata['doi'] ?? null);
    if ($doi && $content_type === 'article') {
        $identifiers[] = $doi;
    }
    $identifiers = array_merge($identifiers, cleanIssns($metadata['issn'] ?? []));
    $form['isbn'] = array_values(array_unique(array_filter($identifiers)));

    /* Override a few keys that use slightly different names in the API. */
    $form['author']      = zlibAuthor($metadata, $book) ?? '';
    $form['language']    = strtolower($metadata['language'] ?? '');
    $form['content_type'] = $content_type;

    /* zlib has no separate issue field; store the issue as the edition. */
    if ($content_type === 'article' && empty($form['edition']) && !empty($metadata['issue'])) {
        $form['edition'] = $metadata['issue'];
    }

    /* ------------------------------------------------------------------
     * 2  Make the request
     * ------------------------------------------------------------------ */
    $url = "https://$zlibHost/papi/book-temporary/{$book->id}";
    $response = zlibHttpRequest($url, http_build_query($form));

    /* ------------------------------------------------------------------
     * 3  Handle the response
     * ------------------------------------------------------------------ */
    $decoded = json_decode($response);
    if (empty($decoded) || empty($decoded->success)) {
        throw new UploadException($response);
    }

    return $decoded->book;
}

function zlibSetFromMeta($book)
{
    $zlibHost = ZLIB_HOST;
    $url = "https://$zlibHost/papi/book-temporary/{$book->id}/set-from-meta";

    // Let the helper do all the cURL plumbing.
    $response = zlibHttpRequest($url);

    // Decode and validate the response.
    $decoded = json_decode($response);
    if (empty($decoded) || empty($decoded->success)) {
        throw new UploadException($response);
    }

    return $decoded->book;
}

function zlibUploadFile($path)
{
    $zlibHost = ZLIB_HOST;
    $url  = "https://$zlibHost/papi/book-temporary/upload";
    $data = ['file' => new CURLFile($path)];

    $response = zlibHttpRequest($url, $data);

    $decoded = json_decode($response);
    if (empty($decoded) || empty($decoded->success)) {
        if (preg_match('/{"success":.*}/', $response, $matches)) {
            $decoded = json_decode($matches[0]);
        }
    }

    if (empty($decoded) || empty($decoded->success)) {
        if (isset($decoded->error) && str_starts_with($decoded->error, 'This book already exist:')) {
            throw new FileAlreadyPresentException($decoded->error);
        }
        throw new UploadException($decoded->error ?? $response);
    }

    return $decoded->book;
}

function zlibMetadataFromIsbn($book)
{
    $zlibHost = ZLIB_HOST;
    $decoded = null;                     // keep the last response (or null)
    $isbns   = explode(',', $book->identifier);

    foreach ($isbns as $isbn) {
        $url  = "https://$zlibHost/papi/book-meta/fetch-by-isbn/{$isbn}";
        $data = ['bookId' => $book->id]; // POST body

        // Delegate the cURL call to the helper.
        $response = zlibHttpRequest($url, $data);

        $decoded = json_decode($response);
        if ($decoded->success) {
            return $decoded;             // first successful lookup
        }
    }

    return $decoded;                     // null or last failed response
}

function zlibFtpUpload($path, $metadata) {
    echo "FTP upload to zlib... ";
    $filename = createFtpFileName($path, $metadata);
    $result = copy($path, zlibFtpUrl($metadata) . $filename);
    if (!$result) {
        echo "failed.\n";
        throw new UploadException("zlib ftp upload");
    } else {
        echo "success.\n";
    }
    return $result;
}

function dotsleep($seconds = 2) {
    for ($i = 0; $i < $seconds; $i++) {
        echo '.';
        sleep(1);
    }
    echo '.';
}

function zlibWebUpload($path, $metadata) {
    echo "Web upload to zlib... ";
    $book = zlibUploadFile($path);
    echo "Sending metadata to zlib.";
    dotsleep();
    try {
        $book = zlibSetFromMeta($book);
    } catch (Exception $e) {
        if (zlibContentType($metadata) === 'book') {
            throw $e;
        }
        echo " Metadata lookup failed, continuing with extracted metadata.";
    }
    dotsleep();
    if (empty($metadata['authors'])) {
        $metadata['authors'] = $book->author;
    }
    if (empty($metadata['authors']) && zlibContentType($metadata) === 'book') {
        $fromZlib = zlibMetadataFromIsbn($book);
        echo '.';
        $metadata['authors'] = $fromZlib->book->author;
    }
    if (empty($metadata['authors'])) {
        $metadata['authors'] = zlibAuthor($metadata, $book);
        if (!empty($metadata['authors'])) {
            echo " Using publisher as author.";
        }
    }
    $book = zlibSetMetadata($book, $metadata);
    dotsleep();
    if (zlibUploadCover($path, $book)) {
        dotsleep();
    }

    if (defined('ZLIB_CONFIRM') && ZLIB_CONFIRM)
        zlibConfirm($book, $metadata);

    echo " done.\n";
    return true;
}

function zlibUpload($path, &$metadata) {
    if (empty($metadata['isbn'])) {
        $metadata['isbn'] = getIsbnFromFile($path);
    }

    if (empty($metadata['year'])) {
        $metadata['year'] = getYearFromFile($path);
    }
    if (empty($metadata['publisher'])) {
        $metadata['publisher'] = getPublisherFromFile($path);
    }
    if (empty($metadata['doi'])) {
        $metadata['doi'] = getDoiFromFile($path);
    }
    if (empty($metadata['issn'])) {
        $metadata['issn'] = getIssnFromFile($path);
    }
    if (empty($metadata['document_type']) && empty($metadata['isbn']) && !empty($metadata['doi'])) {
        $metadata['document_type'] = 'article';
    }

    if (preg_match('~/([0-9A-Fa-f]{32})\.~', $path, $matches)) {
        $md5 = $matches[1];
        if (existsInZlib($md5, zlibContentType($metadata))) {
            return true;
        }
    }

    // TODO temporary, to remove
    // return zlibFtpUpload($path, $metadata);

    if (filesize($path) > 100000000) {
        return zlibFtpUpload($path, $metadata);
    }

    try {
        return zlibWebUpload($path, $metadata);
    } catch (FileAlreadyPresentException $e) {
        throw $e;
    } catch (Exception $e) {
        var_dump($e);
        return zlibFtpUpload($path, $metadata);
    }
}

function zlibFormValues($book_id) {
    $url = "https://$zlibHost/layer/_modals/book_temporary_edit_dialog?id=$book_id";
    return getFormValues(httpGet($url));
}

function verify_ctoken($token) {
    $index = hexdec(substr($token, 0, 1));
    $hash = sha1($token);
    echo "SHA1($token) == \n";
    echo $hash."\n";
    echo str_repeat('  ', $index) . "^^^^ == b00b\n";

    $success = substr($hash, $index * 2, 4) === 'b00b';
    return $success;
}

function calculate_ctoken($token) {
    $index = hexdec(substr($token, 0, 1));
    for ($i = 0; $i < 1e9; $i++) {
        $hash = sha1($token . $i);
        $correct = substr($hash, $index * 2, 4) === 'b00b';
        if ($correct) {
            return $token . $i;
        }
    }
    return false;
}

function _zlibHandleHeaders($curlHandle, $headerData) {
    global $_zlibSessionData;
    if (preg_match('~set-cookie: ([^=;]+)=([^; ]+)~i', $headerData, $matches)) {
        $name = $matches[1];
        $value = $matches[2];
        $_zlibSessionData['cookies'][$name] = $value;
    }
    return strlen($headerData);
}

function zlibHttpRequest($url, $postfields=null, $headers=[]) {
    global $_zlibSessionData;
    $zlibHost = ZLIB_HOST;

    if (empty($_zlibSessionData['cookies']['c_token'])) {
        $_zlibSessionData['cookies']['c_token'] = '1'; // prevent recursive loop
        zlibInitializeCtoken();
    }

    if (defined('ZLIB_COOKIES')) {
        $cookies[] = ZLIB_COOKIES;
    }
    foreach ($_zlibSessionData['cookies'] as $name => $value) {
        $cookies[] = "$name=$value";
    }

    static $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_TIMEOUT, TIMEOUT);
    if (!empty($postfields)) {
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postfields);
    } else {
        curl_setopt($ch, CURLOPT_POSTFIELDS, null);
        curl_setopt($ch, CURLOPT_POST, 0);
    }
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADERFUNCTION, '_zlibHandleHeaders');
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Host: $zlibHost",
        "Origin: https://$zlibHost",
        "Referer: https://$zlibHost/",
        "Cookie: " . implode('; ', $cookies),
        "User-Agent: Mozilla/5.0 (X11; Ubuntu; Linux x86_64; rv:146.0) Gecko/20100101 Firefox/146.0",
        ...$headers,
    ]);

    if (!empty($postfields['file'])) {
        ProgressBar::showFor($ch);
    }

    $response = curl_exec($ch);
    $error = curl_error($ch);

    if (!empty($error)) {
        throw new UnexpectedResponseException($error);
    }

    if (str_contains($response, 'Wait a moment, checking your browser')) {
        $_zlibSessionData['cookies']['c_token'] = null;
        // TODO throw exception when not coming from zlibInitializeCtoken?
        // Perhaps only on POST?
    }

    return $response;
}

function zlibInitializeCtoken() {
    global $_zlibSessionData;
    $zlibHost = ZLIB_HOST;
    $response = zlibHttpRequest("https://$zlibHost/");
    if (preg_match("~const a0_0x2a54=\['([0-9A-F]+)','c_token='~", $response, $matches)) {
        $challenge = $matches[1];
        $token = calculate_ctoken($challenge);
        $_zlibSessionData['cookies']['c_token'] = $token;
        return $token;
    } else {
        throw new UnexpectedResponseException($response);
    }
}

function zlibGetRequestedBooks() {
    $page = 1;
    $retries = 0;
    $zlibHost = ZLIB_HOST;
    $isbns = [];
    $pagesTotal = null;
    $start = microtime(true);
    $startPage = $page;
    while (true) {
        // At this point pages before $page have been fetched, not the current one.
        $fetchedPages = $page - $startPage;
        $remaining = 0;
        if ($pagesTotal !== null && $fetchedPages > 0) {
            $secondsPerPage = (microtime(true) - $start) / $fetchedPages;
            $remainingPages = max(0, $pagesTotal - $page + 1);
            $remaining = (int)ceil($secondsPerPage * $remainingPages / 60);
        }
        echo "$page/" . ($pagesTotal ?? '?') . " ($remaining min remaining)\n";
        $url = "https://$zlibHost/requests?page=$page";
        $response = zlibHttpRequest($url);
        if (preg_match('~pagesTotal:\s*(\d+)~', $response, $matches)) {
            $pagesTotal = (int)$matches[1];
        }
        if (!preg_match_all('~isbn="([0-9]*[0-9X])"~', $response, $matches)) {
            // The last page can be empty legitimately, but an empty earlier page
            // means we got an error page instead of the requested books.
            if ($pagesTotal === null || $page < $pagesTotal) {
                if ($retries++ >= 5) {
                    throw new UnexpectedResponseException("No requested books found on page $page");
                }
                echo "No requested books found on page $page\n";
                sleep(random_int(100, 300));
                continue;
            }
            break;
        }
        foreach ($matches[1] as $isbn) {
            if (strlen($isbn) != 13) {
                $isbn = convertISBN10toISBN13($isbn);
            }
            if (strlen($isbn) == 13) {
                $isbns[] = $isbn;
            }
        }
        // pagesTotal can change while we're retrieving; use the latest value.
        if ($pagesTotal !== null && $page >= $pagesTotal) {
            break;
        }
        $page += 1;
        $retries = 0;
        sleep(random_int(1, 10));
    }
    sort($isbns);
    if (count($isbns) <= 100000) {
        throw new UnexpectedResponseException('Only retrieved ' . count($isbns) . ' requested books');
    }
    atomic_file_put_contents('zlib_requested.txt', implode("\n", $isbns) . "\n");
}
