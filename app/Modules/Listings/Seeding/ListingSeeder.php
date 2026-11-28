<?php

namespace App\Modules\Listings\Seeding;

use Illuminate\Database\ConnectionInterface;

/**
 * Replaces the dealers and listings with synthetic data, inserting in chunks.
 */
final class ListingSeeder
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function seed(int $count, int $dealers, int $seed, int $chunk): void
    {
        $generator = new ListingGenerator($seed);

        $this->db->transaction(function () use ($generator, $count, $dealers, $chunk): void {
            // Restarting identities makes dealer ids 1..$dealers, which the listings refer to.
            $this->db->statement('TRUNCATE TABLE leads, listings, dealers RESTART IDENTITY');

            $this->insert('dealers', $generator->dealers($dealers), $chunk);
            $this->insert('listings', $generator->listings($count, $dealers), $chunk);
        });
    }

    /**
     * @param  iterable<array<string, mixed>>  $rows
     */
    private function insert(string $table, iterable $rows, int $chunk): void
    {
        /** @var list<array<string, mixed>> $buffer */
        $buffer = [];

        foreach ($rows as $row) {
            $buffer[] = $row;

            if (count($buffer) === $chunk) {
                $this->db->table($table)->insert($buffer);
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            $this->db->table($table)->insert($buffer);
        }
    }
}
