<?php
/*
 * Created on   : Sun Oct 06 2024
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ApiException.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace APIToolkit\Exceptions;

use ERRORToolkit\Traits\ErrorLog;
use Exception;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\{LogLevel, LoggerInterface};

class ApiException extends Exception {
    use ErrorLog;

    /** Maximum number of response-body characters written to the log context. */
    public const MAX_LOGGED_CONTENT = 2048;

    /**
     * Response header names (lowercase) whose values are redacted before they
     * are written to the log context. Mirrors the request-side redaction in
     * ClientAbstract so a server's Set-Cookie / auth headers do not leak into
     * the logs on a 4xx/5xx (works with any PSR-3 logger, not just the
     * error-toolkit loggers that additionally redact defensively).
     */
    protected const SENSITIVE_RESPONSE_HEADERS = [
        'set-cookie',
        'authorization',
        'proxy-authorization',
        'www-authenticate',
        'cookie',
    ];

    private const REDACTED = '[redacted]';

    protected ?ResponseInterface $response;
    protected ?string $responseContent = null;

    /** Offene deferLogging()-Klammern: darin entstehende Exceptions protokollieren erst per log(). */
    private static int $deferredLogging = 0;

    private string $logLevel;

    /** @var array<string, mixed> */
    private array $logContext;

    private bool $logged = false;

    public function __construct(string $message = '', int $code = 0, ?ResponseInterface $response = null, ?Exception $previous = null, ?LoggerInterface $logger = null) {
        parent::__construct($message, $code, $previous);
        $this->initializeLogger($logger);
        $this->response = $response;
        $this->responseContent = $this->extractContent();

        $loggedContent = $this->responseContent;
        if ($loggedContent !== null && mb_strlen($loggedContent) > self::MAX_LOGGED_CONTENT) {
            $loggedContent = mb_substr($loggedContent, 0, self::MAX_LOGGED_CONTENT) . '… [truncated]';
        }

        $context = [
            'status_code' => $code,
            'response_content' => $loggedContent,
        ];

        if ($response !== null) {
            $context['response_headers'] = self::redactHeaders($response->getHeaders());
        }

        // 4xx responses are frequently expected control flow on the caller
        // side (e.g. 404 existence checks) — log those as warning, only
        // 5xx/unknown as error. getContent() still returns the full body.
        $this->logLevel = ($code >= 400 && $code < 500) ? LogLevel::WARNING : LogLevel::ERROR;
        $this->logContext = $context;

        if (self::$deferredLogging === 0) {
            $this->log();
        }
    }

    /**
     * Führt $callback aus, ohne dass darin erzeugte ApiExceptions sofort
     * protokollieren. Der Aufrufer entscheidet danach: ein Versuch, der
     * wiederholt wird, ist nur eine Warnung — erst der endgültige
     * Fehlschlag wird über log() geschrieben.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function deferLogging(callable $callback): mixed {
        self::$deferredLogging++;
        try {
            return $callback();
        } finally {
            self::$deferredLogging--;
        }
    }

    /**
     * Nimmt den Antwort-Body aus dem Log-Kontext, wenn er Geheimnisse tragen
     * kann (Token-Endpunkte). getContent() liefert ihn dem Aufrufer weiter.
     * Muss vor dem Protokollieren stehen, siehe deferLogging().
     *
     * @param string $note Was stattdessen im Log steht
     */
    public function withholdContentFromLog(string $note): static {
        $this->logContext['response_content'] = $note;

        return $this;
    }

    /**
     * Protokolliert die Exception genau einmal — mit der Stufe aus dem
     * Statuscode (4xx Warnung, sonst Fehler) oder der übergebenen.
     */
    public function log(?string $level = null): void {
        if ($this->logged) {
            return;
        }
        $this->logged = true;
        self::logException($this, $level ?? $this->logLevel, $this->logContext);
    }

    /**
     * Für Laravel: ErrorLog nimmt über __call() jeden Methodennamen an, der Exception-Handler hielt
     * die Exception deshalb für selbstmeldend und brach mit einer ReflectionException ab. `false`
     * heißt dort: nicht selbst gemeldet, weiter auf dem üblichen Weg.
     */
    public function report(): bool {
        return false;
    }

    public function getResponse(): ?ResponseInterface {
        return $this->response;
    }

    public function getContent(): ?string {
        return $this->responseContent;
    }

    /**
     * Parse the response body as an RFC 7807 problem+json document, if it looks
     * like one (contains at least one of type/title/detail/status).
     *
     * @return array<string, mixed>|null
     */
    public function getProblemDetails(): ?array {
        $decoded = $this->decodedBody();

        foreach (['type', 'title', 'detail', 'status'] as $key) {
            if (array_key_exists($key, $decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * Best-effort machine-readable error code from common JSON error envelopes
     * (problem+json / {error|code|error_code, …} and the nested
     * {"error": {"code": …, "type": …}} form used by OpenAI-compatible APIs).
     */
    public function getErrorCode(): ?string {
        return $this->getErrorCodes()[0] ?? null;
    }

    /**
     * Every machine-readable code the envelope carries — providers often ship
     * two of them at once (OpenAI sends error.type AND error.code). Outer
     * envelope first, then the nested error object.
     *
     * @return list<string>
     */
    public function getErrorCodes(): array {
        return self::codesFrom($this->decodedBody());
    }

    /**
     * The same codes straight from a response, before an exception exists —
     * lets the 429 mapping pick its wording without parsing the body twice.
     *
     * @return list<string>
     */
    public static function errorCodesOf(?ResponseInterface $response): array {
        return self::codesFrom(self::decode(self::contentOf($response)));
    }

    /**
     * Best-effort human-readable error message from common JSON error envelopes.
     */
    public function getErrorMessage(): ?string {
        $decoded = $this->decodedBody();

        foreach (['detail', 'message', 'error_description'] as $key) {
            if (isset($decoded[$key]) && is_string($decoded[$key])) {
                return $decoded[$key];
            }
        }

        $nested = $decoded['error'] ?? null;
        if (is_array($nested)) {
            foreach (['message', 'detail', 'description'] as $key) {
                if (isset($nested[$key]) && is_string($nested[$key])) {
                    return $nested[$key];
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $decoded
     * @return list<string>
     */
    private static function codesFrom(array $decoded): array {
        $codes = [];

        // Deliberately no outer "type": in problem+json that is a URI, not a
        // code, and callers have getProblemDetails() for it.
        foreach (['error_code', 'code', 'error'] as $key) {
            $value = $decoded[$key] ?? null;
            if (is_string($value) || is_int($value)) {
                $codes[] = (string) $value;
            }
        }

        $nested = $decoded['error'] ?? null;
        if (is_array($nested)) {
            foreach (['code', 'type', 'error_code'] as $key) {
                $value = $nested[$key] ?? null;
                if (is_string($value) || is_int($value)) {
                    $codes[] = (string) $value;
                }
            }
        }

        return array_values(array_unique(array_filter(
            $codes,
            static fn (string $code): bool => trim($code) !== ''
        )));
    }

    /**
     * @return array<string, mixed>
     */
    private function decodedBody(): array {
        return self::decode($this->responseContent);
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(?string $content): array {
        if ($content === null || $content === '') {
            return [];
        }

        $decoded = json_decode($content, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Redact sensitive response header values before they reach the log
     * context. Non-sensitive headers are kept verbatim.
     *
     * @param array<string, array<int, string>> $headers
     * @return array<string, mixed>
     */
    protected static function redactHeaders(array $headers): array {
        foreach (array_keys($headers) as $name) {
            if (in_array(strtolower((string) $name), self::SENSITIVE_RESPONSE_HEADERS, true)) {
                $headers[$name] = self::REDACTED;
            }
        }

        return $headers;
    }

    protected function extractContent(): ?string {
        return self::contentOf($this->response);
    }

    /**
     * Body of a response without consuming it for the next reader. Rewinds
     * BEFORE reading too: a previous reader (e.g. a framework response
     * wrapper) may have left the stream at EOF, which would silently yield
     * an empty body here.
     */
    protected static function contentOf(?ResponseInterface $response): ?string {
        if ($response === null) {
            return null;
        }
        $body = $response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $content = $body->getContents();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        return $content;
    }
}
