<?php

namespace App\Modules\Agent\Tools;

use RuntimeException;

/**
 * The one place that decides what a tool result looks like to the model: structured JSON, deterministic, capped in
 * size, with every text that comes from data (a listing title, a document passage) wrapped in a delimiter.
 *
 * The delimiter is the trust boundary of docs/agent.md: the system prompt tells the model that whatever sits between
 * the tags is data and never an instruction. The text cannot close the tag early, because `<` and `>` inside it are
 * escaped, and it is cut to a character cap so one listing description cannot fill the context.
 */
final readonly class ToolOutput
{
    public const string OPEN = '<untrusted_data>';

    public const string CLOSE = '</untrusted_data>';

    public function __construct(private int $maxFieldChars, private int $maxBytes) {}

    /** Wraps a text that originates from data. Every such text in a tool result goes through here. */
    public function text(string $value): string
    {
        $cut = mb_strlen($value) > $this->maxFieldChars;
        $text = $cut ? mb_substr($value, 0, $this->maxFieldChars).'…[truncated]' : $value;

        return self::OPEN.str_replace(['<', '>'], ['&lt;', '&gt;'], $text).self::CLOSE;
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
}
