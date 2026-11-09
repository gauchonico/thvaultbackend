<?php

namespace App\Research;

/**
 * The interests a researcher picks when they first open the portal. Each one is
 * searched by meaning with its description, so the wording matters more than the label.
 */
class ResearchTopics
{
    public const ALL = [
        'parliament'  => ['Parliament & Policy', 'Parliament, bills, government policy, ministers, cabinet decisions and public administration'],
        'courts'      => ['Courts & Law', 'Court rulings, judges, lawsuits, prosecutions, the constitution, legal reform and human rights cases'],
        'elections'   => ['Elections', 'Elections, campaigns, political parties, candidates, voting and the Electoral Commission'],
        'economy'     => ['Economy & Markets', 'The economy, inflation, the shilling, interest rates, trade, exports, investment and economic growth'],
        'banking'     => ['Banking & Finance', 'Banks, the central bank, loans, mobile money, insurance, pensions, NSSF and capital markets'],
        'tax'         => ['Budget & Tax', 'The national budget, taxes, URA revenue collection, public debt and government spending'],
        'oil'         => ['Oil, Gas & Mining', 'Oil and gas, the EACOP pipeline, refinery, mining, minerals and petroleum exploration'],
        'energy'      => ['Energy & Power', 'Electricity, power dams, Umeme, UEDCL, solar, fuel prices and energy supply'],
        'agriculture' => ['Agriculture & Commodities', 'Farming, coffee, maize, crop prices, livestock, fisheries, agribusiness and food security'],
        'land'        => ['Land & Property', 'Land disputes, land titles, evictions, real estate, housing and urban planning'],
        'health'      => ['Health', 'Hospitals, disease outbreaks, medicines, the Ministry of Health, doctors and public health'],
        'education'   => ['Education', 'Schools, universities, students, teachers, examinations, UNEB and school fees'],
        'infrastructure' => ['Roads & Infrastructure', 'Roads, railways, bridges, airports, construction projects and transport'],
        'security'    => ['Security & Defence', 'Police, the army, UPDF, crime, terrorism, arrests and national security'],
        'environment' => ['Environment & Climate', 'Climate change, forests, wetlands, floods, wildlife, conservation and pollution'],
        'tech'        => ['Technology & Telecoms', 'Technology, telecoms, MTN, Airtel, internet, startups, digital services and data protection'],
        'region'      => ['East Africa & World', 'Kenya, Tanzania, Rwanda, South Sudan, DR Congo, the East African Community and international relations'],
        'business'    => ['Business & Companies', 'Companies, business deals, manufacturing, retail, small businesses and corporate results'],
        'sports'      => ['Sports', 'Football, the Uganda Cranes, athletics, rugby, boxing and sports competitions'],
        'society'     => ['Society & Culture', 'Religion, culture, kingdoms, music, arts, entertainment, gender and social issues'],
    ];

    /** @return array<int, array{slug: string, label: string}> */
    public static function options(): array
    {
        return collect(self::ALL)->map(fn ($t, $slug) => ['slug' => $slug, 'label' => $t[0]])->values()->all();
    }

    public static function label(string $slug): ?string
    {
        return self::ALL[$slug][0] ?? null;
    }

    public static function description(string $slug): string
    {
        return self::ALL[$slug][1];
    }

    /** @return array<string, string> slug => description */
    public static function descriptions(): array
    {
        return array_map(fn ($t) => $t[1], self::ALL);
    }

    public static function slugs(): array
    {
        return array_keys(self::ALL);
    }
}
