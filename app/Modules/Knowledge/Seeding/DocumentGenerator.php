<?php

namespace App\Modules\Knowledge\Seeding;

use App\Modules\Knowledge\Enums\DocumentTopic;
use DateTimeImmutable;
use DateTimeZone;
use Generator;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Deterministic synthetic dealer documents: the same seed and dealers always yield the same rows (ADR 0042 for
 * listings has the same property). Every dealer gets a warranty, trade-in, financing and service document,
 * every second one also a returns policy. The main figures of a topic (warranty months and km, financing
 * rates, opening hours, ...) are drawn without replacement from a pool, so no two documents of a topic share
 * them: a question about them has one right document. Every random stream is keyed by seed, dealer and topic,
 * so a document does not depend on which other dealers are seeded.
 */
final class DocumentGenerator
{
    /** The documents of one topic carry unique main figures for this many dealers; beyond it the pool repeats. */
    public const int MAX_DEALERS = 25;

    /** Documents are stamped from this moment, so a seed does not depend on the clock. */
    private const string ANCHOR = '2026-11-01 00:00:00';

    public function __construct(private readonly int $seed) {}

    /**
     * @param  list<array{id: int, name: string, city: string, province: string, phone: string, email: string}>  $dealers
     * @return Generator<int, array{dealer_id: int, topic: string, title: string, body: string, created_at: string, updated_at: string}>
     */
    public function documents(array $dealers): Generator
    {
        foreach ($dealers as $i => $dealer) {
            $topics = [DocumentTopic::Warranty, DocumentTopic::TradeIn, DocumentTopic::Financing, DocumentTopic::Service];
            if ($i % 2 === 0) {
                $topics[] = DocumentTopic::Returns;
            }

            foreach ($topics as $topic) {
                // The returns policy exists for every second dealer, so those dealers take consecutive pool places.
                $place = $topic === DocumentTopic::Returns ? intdiv($i, 2) : $i;

                yield $this->document($dealer, $topic, $place);
            }
        }
    }

    /**
     * @param  array{id: int, name: string, city: string, province: string, phone: string, email: string}  $dealer
     * @return array{dealer_id: int, topic: string, title: string, body: string, created_at: string, updated_at: string}
     */
    private function document(array $dealer, DocumentTopic $topic, int $place): array
    {
        $random = $this->randomizer("document:{$dealer['id']}:{$topic->value}");
        $values = [
            '{name}' => $dealer['name'], '{city}' => $dealer['city'], '{province}' => $dealer['province'],
            '{phone}' => $dealer['phone'], '{email}' => $dealer['email'],
            ...$this->figures($topic, $place, $random),
        ];
        $text = PolicyTexts::for($topic);

        // Paragraphs that carry figures, the two halves of the split sentence (which must stay together) and two
        // paragraphs of general policy, in a random order between the introduction and the closing paragraph.
        $blocks = [...array_map(static fn (string $p): array => [$p], $text['facts']), $text['split']];
        $generic = $random->shuffleArray($text['generic']);
        $blocks[] = [$generic[0]];
        $blocks[] = [$generic[1]];

        $paragraphs = [$text['intro']];
        foreach ($random->shuffleArray($blocks) as $block) {
            array_push($paragraphs, ...$block);
        }
        $paragraphs[] = $text['closing'];

        $stamp = (new DateTimeImmutable(self::ANCHOR, new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        return [
            'dealer_id' => $dealer['id'],
            'topic' => $topic->value,
            'title' => strtr($text['title'], $values),
            'body' => strtr(implode("\n\n", $paragraphs), $values),
            'created_at' => $stamp,
            'updated_at' => $stamp,
        ];
    }

    /**
     * The placeholder values of a topic: main figures from the pool (unique per place), secondary ones at random.
     *
     * @return array<string, string>
     */
    private function figures(DocumentTopic $topic, int $place, Randomizer $random): array
    {
        switch ($topic) {
            case DocumentTopic::Warranty:
                [$months, $distance] = $this->main($topic, $place, [['36', '48', '60', '72', '84'], ['80,000', '100,000', '120,000', '140,000', '160,000']]);

                return [
                    '{pm}' => $months, '{pk}' => $distance,
                    '{bm}' => self::pick($random, ['12', '18', '24', '36']), '{bk}' => self::pick($random, ['20,000', '40,000', '60,000']),
                    '{ded}' => self::pick($random, ['50', '100', '150', '200', '250', '300']), '{rs}' => self::pick($random, ['12', '24', '36', '48']),
                    '{tf}' => self::pick($random, ['50', '75', '100', '125', '150', '200']),
                ];
            case DocumentTopic::TradeIn:
                [$bonus, $age] = $this->main($topic, $place, [['250', '500', '750', '1,000', '1,500'], ['8', '10', '12', '15', '18']]);

                return [
                    '{bonus}' => $bonus, '{amax}' => $age,
                    '{am}' => self::pick($random, ['15', '20', '30', '45']), '{akm}' => self::pick($random, ['200,000', '250,000', '300,000']),
                    '{av}' => self::pick($random, ['3', '5', '7', '10', '14']), '{avkm}' => self::pick($random, ['250', '500', '750', '1,000']),
                ];
            case DocumentTopic::Financing:
                [$low, $high] = $this->main($topic, $place, [['3.99', '4.49', '4.99', '5.49', '5.99', '6.49'], ['9.99', '11.99', '13.99', '15.99', '18.99']]);

                return [
                    '{alo}' => $low, '{ahi}' => $high,
                    '{mt}' => self::pick($random, ['72', '84', '96']), '{ms}' => self::pick($random, ['560', '600', '640', '680']),
                    '{dep}' => self::pick($random, ['500', '1,000', '1,500', '2,000', '2,500', '3,000']),
                ];
            case DocumentTopic::Service:
                [$open, $close] = $this->main($topic, $place, [['7:00 am', '7:30 am', '8:00 am', '8:30 am', '9:00 am'], ['5:00 pm', '5:30 pm', '6:00 pm', '6:30 pm', '7:00 pm', '8:00 pm']]);

                return [
                    '{wo}' => $open, '{wc}' => $close,
                    '{so}' => self::pick($random, ['8:00 am', '9:00 am', '10:00 am']), '{sc}' => self::pick($random, ['1:00 pm', '2:00 pm', '3:00 pm', '4:00 pm']),
                    '{oil}' => self::pick($random, ['64.95', '69.95', '74.95', '79.95', '89.95']), '{sr}' => self::pick($random, ['10', '15', '20', '25', '30']),
                ];
            case DocumentTopic::Returns:
                [$days, $distance] = $this->main($topic, $place, [['3', '5', '7', '10', '14'], ['250', '500', '750', '1,000', '1,500']]);

                return [
                    '{rd}' => $days, '{rkm}' => $distance,
                    '{rf}' => self::pick($random, ['199', '249', '299', '349', '399', '499']), '{rbd}' => self::pick($random, ['3', '5', '7', '10']),
                ];
        }
    }

    /**
     * The main figures at a place of the topic's pool: every combination of the two lists, shuffled once per
     * topic and seed, so places 0, 1, 2, ... get different combinations until the pool is used up.
     *
     * @param  array{list<string>, list<string>}  $lists
     * @return array{string, string}
     */
    private function main(DocumentTopic $topic, int $place, array $lists): array
    {
        $pool = [];
        foreach ($lists[0] as $first) {
            foreach ($lists[1] as $second) {
                $pool[] = [$first, $second];
            }
        }
        $pool = $this->randomizer("pool:{$topic->value}")->shuffleArray($pool);

        return $pool[$place % count($pool)];
    }

    /**
     * @param  list<string>  $options
     */
    private static function pick(Randomizer $random, array $options): string
    {
        return $options[$random->getInt(0, count($options) - 1)];
    }

    private function randomizer(string $stream): Randomizer
    {
        return new Randomizer(new Mt19937(crc32("{$this->seed}:{$stream}")));
    }
}
