<?php

namespace App\Modules\Knowledge\Seeding;

use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Replaces the dealer documents (and with them their chunks) with synthetic ones for a subset of the dealers.
 */
final class DocumentSeeder
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * @return int The number of documents written.
     */
    public function seed(int $dealerCount, int $seed): int
    {
        $dealers = $this->dealers($dealerCount, $seed);
        $rows = iterator_to_array((new DocumentGenerator($seed))->documents($dealers), false);

        $this->db->transaction(function () use ($rows): void {
            $this->db->statement('TRUNCATE TABLE document_chunks, dealer_documents RESTART IDENTITY');
            $this->db->table('dealer_documents')->insert($rows);
        });

        return count($rows);
    }

    /**
     * A subset of the dealers chosen by the seed, in id order.
     *
     * @return list<array{id: int, name: string, city: string, province: string, phone: string, email: string}>
     */
    private function dealers(int $count, int $seed): array
    {
        $all = $this->db->table('dealers')->orderBy('id')->get(['id', 'name', 'city', 'province', 'phone', 'email'])
            ->map(static fn (object $row): array => (array) $row)->all();

        if ($count > count($all)) {
            throw new InvalidArgumentException("Cannot seed documents for {$count} dealers: there are only ".count($all).' dealers. Seed the listings first.');
        }

        $chosen = array_slice((new Randomizer(new Mt19937(crc32("{$seed}:dealers"))))->shuffleArray($all), 0, $count);
        usort($chosen, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        /** @var list<array{id: int, name: string, city: string, province: string, phone: string, email: string}> */
        return $chosen;
    }
}
