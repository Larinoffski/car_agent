<?php

namespace App\Modules\Listings\Seeding;

use App\Modules\Listings\Enums\BodyType;
use App\Modules\Listings\Enums\FuelType;
use Random\Randomizer;

/**
 * Writes the free-text description of a synthetic listing: an opening sentence built from the listing's
 * own attributes plus one to four sentences of use cases, features and condition.
 */
final class DescriptionWriter
{
    private const array BODY_LABELS = [
        'sedan' => 'sedan', 'suv' => 'SUV', 'hatchback' => 'hatchback', 'coupe' => 'coupe',
        'convertible' => 'convertible', 'wagon' => 'wagon', 'pickup' => 'pickup truck',
        'minivan' => 'minivan', 'van' => 'cargo van',
    ];

    private const array FUEL_TEXT = [
        'gasoline' => 'a gasoline engine', 'diesel' => 'a turbo-diesel engine',
        'hybrid' => 'a self-charging hybrid system', 'plug_in_hybrid' => 'a plug-in hybrid system',
        'electric' => 'an all-electric drivetrain',
    ];

    private const array USE_CASES = [
        'sedan' => [
            'A comfortable choice for daily commuting.',
            'Easy to park, which suits city driving.',
            'Quiet and relaxed on the highway, with a trunk that takes a week of groceries.',
        ],
        'suv' => [
            'Roomy enough for the family, with space for strollers and hockey bags.',
            'Confident on snowy roads, which makes it a good winter commuter.',
            'Handles gravel roads and light off-road trails to the cottage.',
        ],
        'hatchback' => [
            'Compact and easy to park, which makes it ideal for city driving.',
            'A practical commuter with a fold-flat rear seat for bulky loads.',
        ],
        'coupe' => [
            'Made for weekend drives and spirited back roads.',
            'A sporty two-door that still works as a daily commuter.',
        ],
        'convertible' => [
            'Open-air driving for summer weekends and coastal roads.',
            'A fun second vehicle for sunny days.',
        ],
        'wagon' => [
            'Plenty of cargo room for camping trips and the family dog.',
            'A comfortable long-distance cruiser that handles winter roads well.',
        ],
        'pickup' => [
            'Built for towing, with a hitch and a capable frame.',
            'Equally at home on a work site and on off-road trails.',
            'The bed takes lumber, bikes and camping gear without a fuss.',
        ],
        'minivan' => [
            'Made for the family, with sliding doors and three rows of seats.',
            'Swallows car seats, luggage and sports gear on long road trips.',
        ],
        'van' => [
            'A work-ready cargo space for trades and deliveries.',
            'A tall load floor and wide doors make daily loading easy.',
        ],
    ];

    private const array FUEL_SENTENCES = [
        'gasoline' => ['A proven engine with reasonable fuel economy for its size.'],
        'diesel' => ['Diesel torque helps with towing and long highway runs.'],
        'hybrid' => ['Hybrid efficiency means excellent fuel economy in city driving.'],
        'plug_in_hybrid' => ['Short trips run on electric power, and the engine covers long distances.'],
        'electric' => ['Charging at home keeps running costs low, and fuel economy is no longer a concern.'],
    ];

    private const array FEATURES = [
        'heated seats', 'a heated steering wheel', 'a backup camera', 'blind-spot monitoring',
        'adaptive cruise control', 'Apple CarPlay and Android Auto', 'a panoramic sunroof',
        'leather seats', 'remote start', 'built-in navigation', 'a tow package', 'all-wheel drive',
        'lane-keeping assist', 'LED headlights', 'a power liftgate', 'a premium sound system',
    ];

    private const array CONDITION = [
        'Accident-free with a clean history report.',
        'One owner since new.',
        'Full service history with records from the dealer.',
        'Comes with a winter package that includes a second set of tires on rims.',
        'Recently serviced and inspected, with new brakes.',
        'Non-smoker vehicle, kept in a garage.',
        'Two sets of keys and all the manuals are included.',
    ];

    private const array CLOSING = [
        'Financing and trade-ins are welcome.',
        'Book a test drive today.',
        'Ready for delivery after a full safety inspection.',
        'Ask us about extended warranty options.',
    ];

    private const array OPENINGS = [
        'This {year} {make} {model} {trim} is a {body} with {km} km on the odometer.',
        'With {km} km on the clock, this {year} {make} {model} {trim} is a {body} powered by {fuel}.',
        'Looking for a {body}? This {year} {make} {model} {trim} has {fuel} and {km} km of honest use.',
        'Our {year} {make} {model} {trim} runs on {fuel} and shifts through a {transmission} gearbox, with {km} km driven.',
    ];

    public function __construct(private readonly Randomizer $random) {}

    public function write(
        string $make,
        string $model,
        int $year,
        string $trim,
        int $mileageKm,
        BodyType $body,
        FuelType $fuel,
        string $transmission,
        bool $underWarranty,
    ): string {
        $sentences = [strtr($this->pick(self::OPENINGS), [
            '{year}' => (string) $year,
            '{make}' => $make,
            '{model}' => $model,
            '{trim}' => $trim,
            '{km}' => number_format($mileageKm),
            '{body}' => self::BODY_LABELS[$body->value],
            '{fuel}' => self::FUEL_TEXT[$fuel->value],
            '{transmission}' => $transmission,
        ])];

        $extras = [
            $this->pick(self::USE_CASES[$body->value]),
            $this->pick(self::FUEL_SENTENCES[$fuel->value]),
            $this->features(),
            $this->pick(self::CONDITION),
            $this->pick(self::CONDITION),
            $underWarranty ? 'Still covered by the remaining manufacturer warranty.' : $this->pick(self::CLOSING),
            $this->pick(self::CLOSING),
        ];

        $count = $this->random->getInt(1, 4);
        foreach (array_slice(array_values(array_unique($this->random->shuffleArray($extras))), 0, $count) as $sentence) {
            $sentences[] = $sentence;
        }

        return implode(' ', $sentences);
    }

    private function features(): string
    {
        $picked = array_map(
            fn (int $i): string => self::FEATURES[$i],
            $this->random->pickArrayKeys(self::FEATURES, $this->random->getInt(2, 3)),
        );
        $last = array_pop($picked);

        return 'Equipped with '.implode(', ', $picked).' and '.$last.'.';
    }

    /**
     * @param  non-empty-list<string>  $list
     */
    private function pick(array $list): string
    {
        return $list[$this->random->getInt(0, count($list) - 1)];
    }
}
