<?php

namespace App\Modules\Listings\Seeding;

use App\Modules\Listings\Enums\BodyType;
use App\Modules\Listings\Enums\FuelType;

/**
 * Fixed list of plausible make and model pairs for the synthetic data.
 */
final class Catalogue
{
    /** @return list<CatalogueEntry> */
    public static function all(): array
    {
        $g = FuelType::Gasoline;
        $d = FuelType::Diesel;
        $h = FuelType::Hybrid;
        $p = FuelType::PlugInHybrid;
        $e = FuelType::Electric;

        return [
            new CatalogueEntry('Toyota', 'Corolla', BodyType::Sedan, [$g, $h], true, 2012, 2026, 26000),
            new CatalogueEntry('Toyota', 'Camry', BodyType::Sedan, [$g, $h], false, 2012, 2026, 33000),
            new CatalogueEntry('Toyota', 'RAV4', BodyType::Suv, [$g, $h, $p], false, 2013, 2026, 37000),
            new CatalogueEntry('Toyota', 'Highlander', BodyType::Suv, [$g, $h], false, 2014, 2026, 49000),
            new CatalogueEntry('Toyota', 'Tacoma', BodyType::Pickup, [$g], true, 2012, 2026, 43000),
            new CatalogueEntry('Toyota', 'Sienna', BodyType::Minivan, [$h], false, 2021, 2026, 51000),
            new CatalogueEntry('Toyota', 'Prius', BodyType::Hatchback, [$h, $p], false, 2012, 2026, 31000),
            new CatalogueEntry('Honda', 'Civic', BodyType::Sedan, [$g], true, 2012, 2026, 27000),
            new CatalogueEntry('Honda', 'Accord', BodyType::Sedan, [$g, $h], false, 2013, 2026, 35000),
            new CatalogueEntry('Honda', 'CR-V', BodyType::Suv, [$g, $h], false, 2012, 2026, 38000),
            new CatalogueEntry('Honda', 'Pilot', BodyType::Suv, [$g], false, 2016, 2026, 51000),
            new CatalogueEntry('Honda', 'Odyssey', BodyType::Minivan, [$g], false, 2012, 2026, 49000),
            new CatalogueEntry('Honda', 'Fit', BodyType::Hatchback, [$g], true, 2012, 2020, 21000),
            new CatalogueEntry('Ford', 'F-150', BodyType::Pickup, [$g, $d, $h], false, 2012, 2026, 53000),
            new CatalogueEntry('Ford', 'Escape', BodyType::Suv, [$g, $h, $p], false, 2013, 2026, 36000),
            new CatalogueEntry('Ford', 'Explorer', BodyType::Suv, [$g, $h], false, 2012, 2026, 49000),
            new CatalogueEntry('Ford', 'Mustang', BodyType::Coupe, [$g], true, 2012, 2026, 46000),
            new CatalogueEntry('Ford', 'Mustang Mach-E', BodyType::Suv, [$e], false, 2021, 2026, 59000),
            new CatalogueEntry('Ford', 'Transit', BodyType::Van, [$g, $d], false, 2015, 2026, 51000),
            new CatalogueEntry('Ford', 'Focus', BodyType::Hatchback, [$g], true, 2012, 2018, 23000),
            new CatalogueEntry('Chevrolet', 'Silverado 1500', BodyType::Pickup, [$g, $d], false, 2012, 2026, 53000),
            new CatalogueEntry('Chevrolet', 'Equinox', BodyType::Suv, [$g], false, 2012, 2026, 34000),
            new CatalogueEntry('Chevrolet', 'Traverse', BodyType::Suv, [$g], false, 2012, 2026, 46000),
            new CatalogueEntry('Chevrolet', 'Malibu', BodyType::Sedan, [$g], false, 2012, 2024, 31000),
            new CatalogueEntry('Chevrolet', 'Camaro', BodyType::Coupe, [$g], true, 2012, 2024, 39000),
            new CatalogueEntry('Chevrolet', 'Bolt EV', BodyType::Hatchback, [$e], false, 2017, 2023, 39000),
            new CatalogueEntry('Mazda', 'Mazda3', BodyType::Hatchback, [$g], true, 2012, 2026, 27000),
            new CatalogueEntry('Mazda', 'CX-5', BodyType::Suv, [$g], false, 2013, 2026, 35000),
            new CatalogueEntry('Mazda', 'CX-9', BodyType::Suv, [$g], false, 2016, 2023, 47000),
            new CatalogueEntry('Mazda', 'MX-5 Miata', BodyType::Convertible, [$g], true, 2012, 2026, 37000),
            new CatalogueEntry('Subaru', 'Outback', BodyType::Wagon, [$g], false, 2012, 2026, 39000),
            new CatalogueEntry('Subaru', 'Forester', BodyType::Suv, [$g], false, 2012, 2026, 35000),
            new CatalogueEntry('Subaru', 'Crosstrek', BodyType::Suv, [$g, $p], false, 2013, 2026, 31000),
            new CatalogueEntry('Subaru', 'WRX', BodyType::Sedan, [$g], true, 2012, 2026, 37000),
            new CatalogueEntry('Hyundai', 'Elantra', BodyType::Sedan, [$g, $h], true, 2012, 2026, 25000),
            new CatalogueEntry('Hyundai', 'Tucson', BodyType::Suv, [$g, $h, $p], false, 2012, 2026, 36000),
            new CatalogueEntry('Hyundai', 'Santa Fe', BodyType::Suv, [$g, $h], false, 2012, 2026, 42000),
            new CatalogueEntry('Hyundai', 'Kona Electric', BodyType::Suv, [$e], false, 2019, 2026, 46000),
            new CatalogueEntry('Hyundai', 'Ioniq 5', BodyType::Suv, [$e], false, 2022, 2026, 56000),
            new CatalogueEntry('Kia', 'Forte', BodyType::Sedan, [$g], true, 2012, 2026, 24000),
            new CatalogueEntry('Kia', 'Sportage', BodyType::Suv, [$g, $h, $p], false, 2012, 2026, 36000),
            new CatalogueEntry('Kia', 'Sorento', BodyType::Suv, [$g, $h, $p], false, 2012, 2026, 43000),
            new CatalogueEntry('Kia', 'Carnival', BodyType::Minivan, [$g], false, 2022, 2026, 47000),
            new CatalogueEntry('Kia', 'Soul', BodyType::Hatchback, [$g, $e], true, 2012, 2025, 25000),
            new CatalogueEntry('Volkswagen', 'Golf', BodyType::Hatchback, [$g, $d], true, 2012, 2024, 28000),
            new CatalogueEntry('Volkswagen', 'Jetta', BodyType::Sedan, [$g, $d], true, 2012, 2026, 26000),
            new CatalogueEntry('Volkswagen', 'Tiguan', BodyType::Suv, [$g], false, 2012, 2026, 37000),
            new CatalogueEntry('Volkswagen', 'ID.4', BodyType::Suv, [$e], false, 2021, 2026, 51000),
            new CatalogueEntry('Nissan', 'Rogue', BodyType::Suv, [$g], false, 2012, 2026, 36000),
            new CatalogueEntry('Nissan', 'Altima', BodyType::Sedan, [$g], false, 2012, 2026, 32000),
            new CatalogueEntry('Nissan', 'Frontier', BodyType::Pickup, [$g], true, 2012, 2026, 41000),
            new CatalogueEntry('Nissan', 'Leaf', BodyType::Hatchback, [$e], false, 2012, 2026, 38000),
            new CatalogueEntry('Ram', '1500', BodyType::Pickup, [$g, $d], false, 2012, 2026, 54000),
            new CatalogueEntry('Ram', 'ProMaster', BodyType::Van, [$g, $d], false, 2014, 2026, 52000),
            new CatalogueEntry('Jeep', 'Wrangler', BodyType::Suv, [$g, $d, $p], true, 2012, 2026, 50000),
            new CatalogueEntry('Jeep', 'Grand Cherokee', BodyType::Suv, [$g, $d, $p], false, 2012, 2026, 55000),
            new CatalogueEntry('Jeep', 'Compass', BodyType::Suv, [$g], true, 2012, 2026, 34000),
            new CatalogueEntry('Dodge', 'Grand Caravan', BodyType::Minivan, [$g], false, 2012, 2020, 36000),
            new CatalogueEntry('Chrysler', 'Pacifica', BodyType::Minivan, [$g, $p], false, 2017, 2026, 49000),
            new CatalogueEntry('BMW', '3 Series', BodyType::Sedan, [$g, $d, $p], true, 2012, 2026, 56000),
            new CatalogueEntry('BMW', 'X3', BodyType::Suv, [$g, $d, $p], false, 2012, 2026, 62000),
            new CatalogueEntry('Mercedes-Benz', 'C-Class', BodyType::Sedan, [$g, $d, $p], false, 2012, 2026, 54000),
            new CatalogueEntry('Audi', 'A4', BodyType::Sedan, [$g, $d], true, 2012, 2026, 51000),
            new CatalogueEntry('Audi', 'Q5', BodyType::Suv, [$g, $d, $p], false, 2012, 2026, 58000),
            new CatalogueEntry('Lexus', 'RX', BodyType::Suv, [$g, $h], false, 2012, 2026, 62000),
            new CatalogueEntry('Lexus', 'ES', BodyType::Sedan, [$g, $h], false, 2013, 2026, 52000),
            new CatalogueEntry('Tesla', 'Model 3', BodyType::Sedan, [$e], false, 2018, 2026, 50000),
            new CatalogueEntry('Tesla', 'Model Y', BodyType::Suv, [$e], false, 2020, 2026, 54000),
            new CatalogueEntry('Volvo', 'XC60', BodyType::Suv, [$g, $p], false, 2012, 2026, 60000),
            new CatalogueEntry('Volvo', 'V60', BodyType::Wagon, [$g, $p], false, 2015, 2023, 48000),
        ];
    }

    public static function find(string $make, string $model): ?CatalogueEntry
    {
        foreach (self::all() as $entry) {
            if ($entry->make === $make && $entry->model === $model) {
                return $entry;
            }
        }

        return null;
    }
}
