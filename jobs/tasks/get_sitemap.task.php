<?php

declare(strict_types=1);

use Pipeliner\Task\TaskContext;

/** Потоково скачивает sitemap во временную директорию запуска и возвращает сведения о файле. */
return static function (TaskContext $context, array $input): array {
    $url = trim((string) ($input['url'] ?? ''));
    $timeout = max(1, (int) ($input['timeout'] ?? 60));
    $maxRedirects = max(1, (int) ($input['max_redirects'] ?? 5));
    $maxBytes = max(1, (int) ($input['max_bytes'] ?? 100 * 1024 * 1024));
    $acceptEncoding = strtolower(trim((string) ($input['accept_encoding'] ?? '')));
    if (!in_array($acceptEncoding, ['', 'identity', 'gzip'], true)) {
        throw new InvalidArgumentException('get_sitemap.task accept_encoding must be empty, identity or gzip.');
    }
    $urlParts = parse_url($url);
    if (
        filter_var($url, FILTER_VALIDATE_URL) === false
        || !is_array($urlParts)
        || !in_array(strtolower((string) ($urlParts['scheme'] ?? '')), ['http', 'https'], true)
        || ($urlParts['host'] ?? '') === ''
        || isset($urlParts['user'])
        || isset($urlParts['pass'])
    ) {
        throw new InvalidArgumentException('get_sitemap.task requires an HTTP(S) URL without embedded credentials.');
    }

    $context->throwIfCancellationRequested();
    $context->progress(5, 'Opening sitemap URL');
    $requestHeaders = [
        'User-Agent: php-pipeliner get_sitemap.task',
        'Accept: application/xml,text/xml,*/*;q=0.1',
        'Connection: close',
    ];
    if ($acceptEncoding !== '') { $requestHeaders[] = "Accept-Encoding: {$acceptEncoding}"; }
    $streamContext = stream_context_create([
        'http' => [
            'method' => 'GET',
            'protocol_version' => 1.1,
            'timeout' => $timeout,
            'ignore_errors' => true,
            'follow_location' => true,
            'max_redirects' => $maxRedirects,
            'header' => $requestHeaders,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
        ],
    ]);

    $requestError = null;
    /** Перехватывает предупреждение HTTP wrapper для диагностического сообщения в stderr-логе таска. */
    set_error_handler(static function (int $severity, string $message) use (&$requestError): bool {
        $requestError = $message;

        return true;
    });
    $startedAt = hrtime(true);
    try {
        $source = fopen($url, 'rb', false, $streamContext);
        $responseHeaders = $http_response_header ?? [];
    } finally {
        restore_error_handler();
    }
    if ($source === false) {
        $elapsedMilliseconds = (int) round((hrtime(true) - $startedAt) / 1_000_000);
        throw new RuntimeException(sprintf(
            'get_sitemap.task failed for %s after %d ms: %s',
            $url,
            $elapsedMilliseconds,
            $requestError ?? 'the HTTP request failed before a response was received',
        ));
    }

    $statusCode = null; $contentLength = null; $contentEncoding = 'identity';
    foreach ($responseHeaders as $header) {
        // Выделяет код из HTTP status line и сбрасывает метаданные при переходе к следующему redirect-ответу.
        if (preg_match('/^HTTP\/\S+\s+(\d{3})(?:\s|$)/i', (string) $header, $statusMatches) === 1) {
            $statusCode = (int) $statusMatches[1];
            $contentLength = null;
            $contentEncoding = 'identity';
            continue;
        }
        // Принимает только целочисленный Content-Length текущего, то есть последнего, HTTP-ответа.
        if (preg_match('/^Content-Length:\s*(\d+)\s*$/i', (string) $header, $lengthMatches) === 1) {
            $contentLength = (int) $lengthMatches[1];
        }
        // Извлекает Content-Encoding итогового ответа; поддерживаются несжатое тело и gzip.
        if (preg_match('/^Content-Encoding:\s*([^\s,;]+)\s*$/i', (string) $header, $encodingMatches) === 1) {
            $contentEncoding = strtolower($encodingMatches[1]);
        }
    }
    if ($statusCode !== 200) {
        fclose($source);
        $elapsedMilliseconds = (int) round((hrtime(true) - $startedAt) / 1_000_000);
        throw new RuntimeException(sprintf(
            'get_sitemap.task failed for %s after %d ms: expected HTTP 200, received %s',
            $url,
            $elapsedMilliseconds,
            $statusCode === null ? 'no valid HTTP status' : "HTTP {$statusCode}",
        ));
    }
    if ($contentEncoding === 'x-gzip') { $contentEncoding = 'gzip'; }
    if (!in_array($contentEncoding, ['identity', 'gzip'], true)) {
        fclose($source);
        throw new RuntimeException("get_sitemap.task received unsupported Content-Encoding {$contentEncoding} from {$url}");
    }
    if ($contentEncoding === 'identity' && $contentLength !== null && $contentLength > $maxBytes) {
        fclose($source);
        throw new RuntimeException("get_sitemap.task refused {$url}: Content-Length {$contentLength} exceeds limit {$maxBytes} bytes");
    }
    if ($contentEncoding === 'gzip') {
        if (!extension_loaded('zlib')) {
            fclose($source);
            throw new RuntimeException('get_sitemap.task requires ext-zlib to decode a gzip response.');
        }
        $inflateFilter = stream_filter_append($source, 'zlib.inflate', STREAM_FILTER_READ, ['window' => 31]);
        if ($inflateFilter === false) {
            fclose($source);
            throw new RuntimeException("get_sitemap.task cannot enable gzip decompression for {$url}");
        }
    }

    $temporaryPath = tempnam($context->workDirectory(), 'sitemap-');
    if ($temporaryPath === false) {
        fclose($source);
        throw new RuntimeException('get_sitemap.task cannot create a temporary file.');
    }
    $destination = fopen($temporaryPath, 'wb');
    if ($destination === false) {
        fclose($source);
        unlink($temporaryPath);
        throw new RuntimeException("get_sitemap.task cannot open temporary file: {$temporaryPath}");
    }

    $bytes = 0; $lastProgress = 5; $hash = hash_init('sha256');
    try {
        while (!feof($source)) {
            $context->throwIfCancellationRequested();
            $chunk = fread($source, 65536);
            if ($chunk === false) { throw new RuntimeException("get_sitemap.task cannot read response from {$url}"); }
            if ($chunk === '') {
                $metadata = stream_get_meta_data($source);
                if (($metadata['timed_out'] ?? false) === true) { throw new RuntimeException("get_sitemap.task timed out while downloading {$url}"); }
                usleep(10000);
                continue;
            }
            $chunkBytes = strlen($chunk);
            if ($bytes + $chunkBytes > $maxBytes) { throw new RuntimeException("get_sitemap.task exceeded limit {$maxBytes} bytes for {$url}"); }

            $offset = 0;
            while ($offset < $chunkBytes) {
                $written = fwrite($destination, substr($chunk, $offset));
                if ($written === false || $written === 0) { throw new RuntimeException("get_sitemap.task cannot write temporary file: {$temporaryPath}"); }
                $offset += $written;
            }
            hash_update($hash, $chunk);
            $bytes += $chunkBytes;
            if ($contentEncoding === 'identity' && $contentLength !== null && $contentLength > 0) {
                $progress = min(95, 5 + (int) floor($bytes / $contentLength * 90));
                if ($progress >= $lastProgress + 5) { $context->progress($progress, "Downloaded {$bytes} bytes"); $lastProgress = $progress; }
            }
        }
        if ($contentEncoding === 'identity' && $contentLength !== null && $bytes !== $contentLength) {
            throw new RuntimeException("get_sitemap.task failed for {$url}: incomplete response; expected {$contentLength} bytes, received {$bytes}");
        }
        if (!fflush($destination)) { throw new RuntimeException("get_sitemap.task cannot flush temporary file: {$temporaryPath}"); }
    } catch (Throwable $error) {
        fclose($source);
        fclose($destination);
        if ((file_exists($temporaryPath) || is_link($temporaryPath)) && !unlink($temporaryPath)) {
            throw new RuntimeException("get_sitemap.task failed and cannot remove partial file: {$temporaryPath}", 0, $error);
        }
        throw $error;
    }
    fclose($source);
    fclose($destination);

    $elapsedMilliseconds = (int) round((hrtime(true) - $startedAt) / 1_000_000);
    $context->progress(100, "Downloaded {$bytes} bytes");
    fwrite(STDOUT, sprintf(
        "[get_sitemap.task] OK: downloaded %d bytes from %s to %s in %d ms\n",
        $bytes,
        $url,
        $temporaryPath,
        $elapsedMilliseconds,
    ));

    return [
        'path' => $temporaryPath,
        'filename' => basename($temporaryPath),
        'bytes' => $bytes,
        'sha256' => hash_final($hash),
        'url' => $url,
        'status_code' => $statusCode,
        'requested_encoding' => $acceptEncoding === '' ? null : $acceptEncoding,
        'content_encoding' => $contentEncoding,
        'elapsed_ms' => $elapsedMilliseconds,
    ];
};
