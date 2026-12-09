<?php

namespace App\Modules\Listings\Benchmark;

/**
 * One row of the explain table: what `EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)` says about one run of a query.
 */
final readonly class PlanSummary
{
    public function __construct(
        public string $nodes,
        public int $rowsRead,
        public int $rowsReturned,
        public int $bufferHits,
        public int $bufferReads,
        public float $milliseconds,
    ) {}

    /** @param array<string, mixed> $explain The one element of the JSON array EXPLAIN returns. */
    public static function fromExplain(array $explain): self
    {
        /** @var array<string, mixed> $root */
        $root = $explain['Plan'];
        $names = [];
        $read = 0;
        self::walk($root, $names, $read);

        return new self(
            implode(' > ', $names),
            $read,
            self::int($root, 'Actual Rows'),
            self::int($root, 'Shared Hit Blocks'),
            self::int($root, 'Shared Read Blocks'),
            is_numeric($explain['Execution Time'] ?? null) ? (float) $explain['Execution Time'] : 0.0,
        );
    }

    /**
     * The path down the plan (one child per level is enough for these queries) and the rows the table scans touched: the ones
     * they returned plus the ones a filter or a recheck threw away, over all loops. A bitmap index scan counts index entries, not rows.
     *
     * @param  array<string, mixed>  $node
     * @param  list<string>  $names
     */
    private static function walk(array $node, array &$names, int &$read): void
    {
        $type = is_string($node['Node Type'] ?? null) ? $node['Node Type'] : '?';
        $index = is_string($node['Index Name'] ?? null) ? " ({$node['Index Name']})" : '';
        $names[] = $type.$index;

        if (str_contains($type, 'Scan') && $type !== 'Bitmap Index Scan') {
            $loops = max(1, self::int($node, 'Actual Loops'));
            $read += ($loops * (self::int($node, 'Actual Rows') + self::int($node, 'Rows Removed by Filter') + self::int($node, 'Rows Removed by Index Recheck')));
        }

        $children = $node['Plans'] ?? [];
        if (is_array($children)) {
            foreach ($children as $child) {
                if (is_array($child)) {
                    /** @var array<string, mixed> $child */
                    self::walk($child, $names, $read);
                }
            }
        }
    }

    /** @param array<string, mixed> $node */
    private static function int(array $node, string $key): int
    {
        return is_numeric($node[$key] ?? null) ? (int) $node[$key] : 0;
    }
}
