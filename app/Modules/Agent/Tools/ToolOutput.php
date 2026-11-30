<?php

namespace App\Modules\Agent\Tools;

use Closure;
use RuntimeException;

/**
 * The one place that decides what a tool result looks like to the model: structured JSON, deterministic, capped in
 * size, with every text that comes from data (a listing title, a document passage) wrapped in a delimiter.
 *
 * The delimiter is the trust boundary of docs/agent.md: the system prompt tells the model that whatever sits between
 * the tags is data and never an instruction. The text cannot close the tag early, because `<` and `>` inside it are
 * escaped, and `&` is escaped first so that a text which already contains `&lt;` stays distinguishable from an
 * escaped `<`. It is cut to a character cap (before escaping) so one listing description cannot fill the context.
 */
final readonly class ToolOutput
{
    public const string OPEN = '<untrusted_data>';

    public const string CLOSE = '</untrusted_data>';

    /** The shortest field cap `encodeShrinking` tries before it gives up. */
    public const int MIN_FIELD_CHARS = 8;

    public function __construct(private int $maxFieldChars, private int $maxBytes) {}

    /** Wraps a text that originates from data. Every such text in a tool result goes through here. */
    public function text(string $value): string
    {
        $cut = mb_strlen($value) > $this->maxFieldChars;
        $text = $cut ? mb_substr($value, 0, $this->maxFieldChars).'…[truncated]' : $value;

        return self::OPEN.self::escape($text).self::CLOSE;
    }

    /** The one escaping rule for text that is put between delimiters for the model: `&` first, then `<` and `>`. */
    public static function escape(string $value): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $value);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  string|null  $listKey  The payload entry that holds a list of items; trailing items are dropped to fit the cap.
     *
     * @throws RuntimeException When the payload does not fit the cap even without the items of the list.
     */
    public function encode(array $payload, ?string $listKey = null): EncodedOutput
    {
        /** @var list<mixed> $items */
        $items = $listKey === null ? [] : (array) $payload[$listKey];
        $kept = count($items);
        $dropped = false;

        while (true) {
            if ($listKey !== null) {
                $payload[$listKey] = array_slice($items, 0, $kept);
            }
            if ($dropped) {
                $payload['truncated'] = true;
            }

            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (strlen($json) <= $this->maxBytes) {
                return new EncodedOutput($json, $listKey === null ? 0 : $kept);
            }
            if ($listKey === null || $kept === 0) {
                throw new RuntimeException("The tool result exceeds {$this->maxBytes} bytes.");
            }

            $kept--;
            $dropped = true;
        }
    }

    /**
     * For a payload without a list to drop from (one listing, a comparison): when it does not fit the byte cap, the
     * texts are cut shorter, the cap halving each time, until it does. A shortened result carries `truncated: true`.
     * Always fits unless even texts of MIN_FIELD_CHARS characters do not, which only a tiny byte cap can cause.
     *
     * @param  Closure(self): array<string, mixed>  $build  Builds the payload with the ToolOutput it is given, which wraps texts at the current cap.
     *
     * @throws RuntimeException When the payload does not fit even with the shortest texts.
     */
    public function encodeShrinking(Closure $build): EncodedOutput
    {
        $cap = $this->maxFieldChars;

        while (true) {
            $output = new self($cap, $this->maxBytes);
            $payload = $build($output);
            if ($cap < $this->maxFieldChars) {
                $payload['truncated'] = true;
            }

            try {
                return $output->encode($payload);
            } catch (RuntimeException $e) {
                if ($cap <= self::MIN_FIELD_CHARS) {
                    throw $e;
                }
                $cap = max(self::MIN_FIELD_CHARS, intdiv($cap, 2));
            }
        }
    }
}
