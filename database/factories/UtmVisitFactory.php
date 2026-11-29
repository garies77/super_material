<?php

namespace Database\Factories;

use App\Models\UtmVisit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UtmVisit>
 */
class UtmVisitFactory extends Factory
{
    public function definition(): array
    {
        return [
            'utm_source' => 'instagram',
            'utm_medium' => 'social',
            'utm_campaign' => 'promo-'.fake()->slug(1),
            'utm_content' => null,
            'page_path' => '/',
            'user_agent' => 'Mozilla/5.0',
            'created_at' => now(),
        ];
    }

    /** Kunjungan dari tautan kampanye tertentu, mis. nopa/email/tender-2026-11-29 (content opsional). */
    public function campaign(string $source, ?string $medium, ?string $campaign, ?string $content = null): static
    {
        return $this->state(['utm_source' => $source, 'utm_medium' => $medium, 'utm_campaign' => $campaign, 'utm_content' => $content]);
    }
}
