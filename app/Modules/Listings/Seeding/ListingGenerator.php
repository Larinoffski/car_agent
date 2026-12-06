<?php

namespace App\Modules\Listings\Seeding;

use App\Modules\Listings\Enums\FuelType;
use App\Modules\Listings\Enums\ListingStatus;
use App\Modules\Listings\Enums\Transmission;
use DateTimeImmutable;
use DateTimeZone;
use Generator;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Deterministic synthetic dealers and listings: the same seed always yields the same rows.
 * Each method owns its random stream, so the output does not depend on call order.
 */
final class ListingGenerator
{
    /** Listing ages are measured from this moment, so a seed does not depend on the clock. */
    private const string ANCHOR = '2026-11-01 00:00:00';

    private const int CURRENT_YEAR = 2026;

    /** @var list<array{string, string, string}> city, province, area code */
    private const array CITIES = [
        ['Toronto', 'ON', '416'], ['Ottawa', 'ON', '613'], ['Mississauga', 'ON', '905'], ['Hamilton', 'ON', '905'],
        ['London', 'ON', '519'], ['Montreal', 'QC', '514'], ['Quebec City', 'QC', '418'], ['Laval', 'QC', '450'],
        ['Vancouver', 'BC', '604'], ['Victoria', 'BC', '250'], ['Kelowna', 'BC', '250'], ['Calgary', 'AB', '403'],
        ['Edmonton', 'AB', '780'], ['Red Deer', 'AB', '403'], ['Winnipeg', 'MB', '204'], ['Brandon', 'MB', '204'],
        ['Saskatoon', 'SK', '306'], ['Regina', 'SK', '306'], ['Halifax', 'NS', '902'], ['Moncton', 'NB', '506'],
        ['Fredericton', 'NB', '506'], ["St. John's", 'NL', '709'], ['Charlottetown', 'PE', '902'], ['Whitehorse', 'YT', '867'],
    ];

    private const array NAME_START = [
        'Maple', 'Northern', 'Lakeshore', 'Summit', 'Prairie', 'Harbour', 'Pinecrest', 'Capital', 'Riverside',
        'Westgate', 'Eastside', 'Granite', 'Cedar', 'Boreal', 'Crown', 'Heritage', 'Skyline', 'Evergreen',
    ];

    private const array NAME_END = ['Auto', 'Motors', 'Auto Group', 'Car Centre', 'Automotive', 'Motor Sales'];

    private const array TRIMS = ['Base', 'LX', 'EX', 'SE', 'Sport', 'Limited', 'Touring', 'Premium', 'Trend'];

    public function __construct(private readonly int $seed) {}

    /**
     * @return Generator<int, array{name: string, city: string, province: string, phone: string, email: string, created_at: string, updated_at: string}>
     */
    public function dealers(int $count): Generator
    {
        $random = $this->randomizer('dealers');
        $stamp = $this->anchor()->format('Y-m-d H:i:s');

        for ($n = 1; $n <= $count; $n++) {
            [$city, $province, $area] = self::CITIES[$random->getInt(0, count(self::CITIES) - 1)];
            $name = self::NAME_START[$random->getInt(0, count(self::NAME_START) - 1)].' '
                .self::NAME_END[$random->getInt(0, count(self::NAME_END) - 1)];

            yield [
                'name' => $name,
                'city' => $city,
                'province' => $province,
                'phone' => sprintf('+1 %s 555 01%02d', $area, $random->getInt(0, 99)),
                'email' => 'sales@'.strtolower(str_replace(' ', '-', $name))."-$n.example",
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ];
        }
    }

    /**
     * @param  int  $dealers  Listings point at dealer ids 1 to this number.
     * @return Generator<int, array{dealer_id: int, make: string, model: string, year: int, mileage_km: int, price_cents: int, body_type: string, transmission: string, fuel_type: string, title: string, description: string, status: string, created_at: string, updated_at: string}>
     */
    public function listings(int $count, int $dealers): Generator
    {
        $random = $this->randomizer('listings');
        $catalogue = Catalogue::all();
        $writer = new DescriptionWriter($random);
        $anchor = $this->anchor();

        for ($n = 0; $n < $count; $n++) {
            $entry = $catalogue[$random->getInt(0, count($catalogue) - 1)];
            $year = $random->getInt($entry->yearFrom, $entry->yearTo);
            $age = self::CURRENT_YEAR - $year;
            $fuel = $entry->fuels[$random->getInt(0, count($entry->fuels) - 1)];
            $transmission = $fuel !== FuelType::Electric && $entry->manualAvailable && $random->getInt(1, 100) <= 25
                ? Transmission::Manual
                : Transmission::Automatic;
            $mileage = $age === 0
                ? $random->getInt(10, 9000)
                : $age * $random->getInt(7000, 22000) + $random->getInt(0, 5000);
            $trim = self::TRIMS[$random->getInt(0, count(self::TRIMS) - 1)];
            $createdAt = $anchor->modify('-'.$random->getInt(0, 150 * 86400).' seconds')->format('Y-m-d H:i:s');

            yield [
                'dealer_id' => $random->getInt(1, $dealers),
                'make' => $entry->make,
                'model' => $entry->model,
                'year' => $year,
                'mileage_km' => $mileage,
                'price_cents' => $this->priceCents($random, $entry, $fuel, $age),
                'body_type' => $entry->body->value,
                'transmission' => $transmission->value,
                'fuel_type' => $fuel->value,
                'title' => "$year {$entry->make} {$entry->model} $trim",
                'description' => $writer->write($entry->make, $entry->model, $year, $trim, $mileage, $entry->body, $fuel, $transmission->value, $age <= 3),
                'status' => $random->getInt(1, 100) <= 10 ? ListingStatus::Sold->value : ListingStatus::Active->value,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ];
        }
    }

    private function priceCents(Randomizer $random, CatalogueEntry $entry, FuelType $fuel, int $age): int
    {
        $value = (float) $entry->msrpDollars * 0.87 ** $age * $random->getFloat(0.9, 1.1);
        $value *= match ($fuel) {
            FuelType::Electric, FuelType::PlugInHybrid => 1.08,
            FuelType::Diesel => 1.05,
            default => 1.0,
        };

        // Whole fifty-dollar steps, never below 1500 dollars.
        return max(30, (int) round($value / 50.0)) * 5000;
    }

    private function anchor(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::ANCHOR, new DateTimeZone('UTC'));
    }

    private function randomizer(string $stream): Randomizer
    {
        return new Randomizer(new Mt19937(crc32("$stream:{$this->seed}")));
    }
}
