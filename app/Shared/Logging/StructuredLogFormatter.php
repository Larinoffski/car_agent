<?php

namespace App\Shared\Logging;

use Monolog\Formatter\JsonFormatter;
use Monolog\LogRecord;

/**
 * One JSON object per line for the `stderr` channel (ADR 0073). The correlation fields that the Context facade puts
 * into a record's `extra` (`request_id`, `conversation_id`) move to the top level, where a log platform indexes them;
 * what is left of `extra` and the record's own context stay in `extra` and `context`. An exception anywhere in the
 * context is written as fields (class, message, code, file, line, trace), never as a multi-line text.
 *
 * Holds no state between records: the environment is read from the configuration when a record is formatted.
 */
final class StructuredLogFormatter extends JsonFormatter
{
    private const array CORRELATION_KEYS = ['request_id', 'conversation_id'];

    public function __construct()
    {
        parent::__construct(self::BATCH_MODE_JSON, true, true, true);
    }

    public function format(LogRecord $record): string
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
