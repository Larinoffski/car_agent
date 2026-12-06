<?php

namespace App\Shared\Logging;

use App\Shared\Events\FailureText;
use App\Shared\Llm\LlmErrorText;
use Monolog\Formatter\JsonFormatter;
use Monolog\LogRecord;
use Throwable;

/**
 * One JSON object per line for the `stderr` channel (ADR 0073). The correlation fields that the Context facade puts
 * into a record's `extra` (`request_id`, `conversation_id`) move to the top level, where a log platform indexes them;
 * what is left of `extra` and the record's own context stay in `extra` and `context`. An exception anywhere in the
 * context is written as fields (class, message, code, file, line, trace), never as a multi-line text. The message of
 * an exception is not the raw one: an arbitrary message can hold bound SQL values, user text or a provider response, so
 * it goes through the codebase's whitelisting helpers (LlmErrorText::of, then FailureText::of), for the exception and
 * for each `previous`. The trace holds `file:line` only, never argument values.
 *
 * It never throws into the logging call site: any failure writes a fixed minimal JSON line. A string longer than
 * MAX_STRING_CHARS is cut with a visible marker.
 *
 * Holds no state between records: the environment is read from the configuration when a record is formatted.
 */
final class StructuredLogFormatter extends JsonFormatter
{
    public const int MAX_STRING_CHARS = 4096;

    private const string FALLBACK_LINE = '{"level":"error","message":"A log record could not be formatted."}';

    private const array CORRELATION_KEYS = ['request_id', 'conversation_id'];

    public function __construct()
    {
        parent::__construct(self::BATCH_MODE_JSON, true, true, true);
    }

    public function format(LogRecord $record): string
    {
        try {
            return $this->build($record);
        } catch (Throwable) {
            return self::FALLBACK_LINE."\n";
        }
    }

    protected function normalizeException(Throwable $e, int $depth = 0): array
    {
        $data = parent::normalizeException($e, $depth);
        if (array_key_exists('message', $data)) {
            $data['message'] = LlmErrorText::of($e) ?? FailureText::of($e);
        }

        return $data;
    }

    protected function normalize(mixed $data, int $depth = 0): mixed
    {
        $normalized = parent::normalize($data, $depth);

        // An object that is not text, a date or an exception is not serialised by its properties (they can hold anything).
        if (is_object($normalized) && ! $normalized instanceof \JsonSerializable) {
            return '[object '.$normalized::class.']';
        }

        return is_string($normalized) ? $this->cut($normalized) : $normalized;
    }

    /** Replaces invalid UTF-8 and cuts the text to MAX_STRING_CHARS, with a marker that says how much was dropped. */
    private function cut(string $text): string
    {
        $text = (string) mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $length = mb_strlen($text);

        return $length > self::MAX_STRING_CHARS
            ? mb_substr($text, 0, self::MAX_STRING_CHARS).'...[truncated '.($length - self::MAX_STRING_CHARS).' chars]'
            : $text;
    }

    private function build(LogRecord $record): string
    {
        $data = [
            'timestamp' => $record->datetime->format('Y-m-d\TH:i:s.vP'),
            'level' => strtolower($record->level->getName()),
            'message' => $record->message,
            'environment' => config('app.env'),
        ];

        $extra = $record->extra;
        foreach (self::CORRELATION_KEYS as $key) {
            if (isset($extra[$key])) {
                $data[$key] = $extra[$key];
            }
            unset($extra[$key]);
        }

        $context = $record->context;
        if (array_key_exists('exception', $context)) {
            $data['exception'] = $context['exception'];
            unset($context['exception']);
        }
        $data['context'] = $context;
        $data['extra'] = $extra;

        /** @var array<string, mixed> $normalized */
        $normalized = $this->normalize($data);
        if ($normalized['context'] === [] || $normalized['context'] === null) {
            unset($normalized['context']);
        }
        if ($normalized['extra'] === [] || $normalized['extra'] === null) {
            unset($normalized['extra']);
        }

        return $this->toJson($normalized, true)."\n";
    }
}
