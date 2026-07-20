<?php

declare(strict_types=1);

use Pipeliner\Task\TaskContext;

/** Выполняет GET-запрос sitemap URL и возвращает результат только при итоговом HTTP 200. */
return static function (TaskContext $context, array $input): array {
    $url = trim((string) ($input['url'] ?? ''));
    $timeout = max(1, (int) ($input['timeout'] ?? 60));
    $maxRedirects = max(1, (int) ($input['max_redirects'] ?? 5));
    $acceptEncoding = strtolower(trim((string) ($input['accept_encoding'] ?? '')));
    if (!in_array($acceptEncoding, ['', 'identity', 'gzip'], true)) {
        throw new InvalidArgumentException('touch_sitemap.task accept_encoding must be empty, identity or gzip.');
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
        throw new InvalidArgumentException('touch_sitemap.task requires an HTTP(S) URL without embedded credentials.');
    }

    $context->throwIfCancellationRequested();
    $context->progress(10, 'Requesting sitemap URL');
    $requestHeaders = [
        'User-Agent: php-pipeliner touch_sitemap.task',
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
    /** Перехватывает предупреждение HTTP wrapper, чтобы оно попало в контролируемое сообщение ошибки таска. */
    set_error_handler(static function (int $severity, string $message) use (&$requestError): bool {
        $requestError = $message;

        return true;
    });
    $startedAt = hrtime(true);
    try {
        $stream = fopen($url, 'rb', false, $streamContext);
        $responseHeaders = $http_response_header ?? [];
    } finally {
        restore_error_handler();
    }
    $elapsedMilliseconds = (int) round((hrtime(true) - $startedAt) / 1_000_000);

    if ($stream === false) {
        throw new RuntimeException(sprintf(
            'touch_sitemap.task failed for %s after %d ms: %s',
            $url,
            $elapsedMilliseconds,
            $requestError ?? 'the HTTP request failed before a response was received',
        ));
    }
    fclose($stream);
    $context->throwIfCancellationRequested();

    $statusCode = null;
    foreach ($responseHeaders as $header) {
        // Выделяет трёхзначный код из HTTP status line; последнее совпадение является итогом после redirect-ответов.
        if (preg_match('/^HTTP\/\S+\s+(\d{3})(?:\s|$)/i', (string) $header, $matches) === 1) {
            $statusCode = (int) $matches[1];
        }
    }
    if ($statusCode !== 200) {
        throw new RuntimeException(sprintf(
            'touch_sitemap.task failed for %s after %d ms: expected HTTP 200, received %s',
            $url,
            $elapsedMilliseconds,
            $statusCode === null ? 'no valid HTTP status' : "HTTP {$statusCode}",
        ));
    }

    $context->progress(100, 'Sitemap returned HTTP 200');
    fwrite(STDOUT, sprintf(
        "[touch_sitemap.task] OK: HTTP 200 from %s in %d ms\n",
        $url,
        $elapsedMilliseconds,
    ));

    return [
        'url' => $url,
        'status_code' => $statusCode,
        'requested_encoding' => $acceptEncoding === '' ? null : $acceptEncoding,
        'elapsed_ms' => $elapsedMilliseconds,
    ];
};
