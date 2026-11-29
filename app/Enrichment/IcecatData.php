<?php

namespace App\Enrichment;

use Illuminate\Support\Arr;

/**
 * Reads an Icecat product sheet (Live API JSON, the "data" part). Always by name, never by position
 * (lesson from the n8n workflow, docs/VERRIJKING.md).
 */
class IcecatData
{
    public function __construct(private readonly array $data) {}

    public function title(): ?string
    {
        return $this->text('GeneralInfo.TitleInfo.GeneratedIntTitle')
            ?? $this->text('GeneralInfo.Title')
            ?? $this->text('GeneralInfo.ProductName');
    }

    public function brand(): ?string
    {
        return $this->text('GeneralInfo.BrandInfo.BrandName') ?? $this->text('GeneralInfo.Brand');
    }

    public function partCode(): ?string
    {
        return $this->text('GeneralInfo.BrandPartCode');
    }

    public function category(): ?string
    {
        return $this->text('GeneralInfo.Category.Name.Value');
    }

    public function shortDescription(): ?string
    {
        return $this->text('GeneralInfo.SummaryDescription.ShortSummaryDescription');
    }

    public function longDescription(): ?string
    {
        return $this->text('GeneralInfo.SummaryDescription.LongSummaryDescription')
            ?? $this->text('GeneralInfo.Description.LongDesc');
    }

    /** @return list<string> */
    public function bulletPoints(): array
    {
        return array_values(array_filter(array_map('trim', (array) Arr::get($this->data, 'GeneralInfo.GeneratedBulletPoints.Values', []))));
    }

    /** @return list<string> main picture first, then the gallery; no duplicates */
    public function images(int $max = 5): array
    {
        $urls = [Arr::get($this->data, 'Image.HighPic')];

        foreach ((array) Arr::get($this->data, 'Gallery', []) as $picture) {
            $urls[] = $picture['Pic'] ?? null;
        }

        return array_slice(array_values(array_unique(array_filter($urls, fn ($u) => is_string($u) && str_starts_with($u, 'http')))), 0, $max);
    }

    /** A leaflet or manufacturer page from the multimedia list, if any. */
    public function manufacturerUrl(): ?string
    {
        foreach ((array) Arr::get($this->data, 'Multimedia', []) as $item) {
            if (is_string($item['URL'] ?? null) && str_starts_with($item['URL'], 'http')) {
                return $item['URL'];
            }
        }

        return null;
    }

    /**
     * Every feature as name => presentation value ("Resolutie" => "3840 x 2160 Pixels").
     *
     * @return array<string, string>
     */
    public function features(): array
    {
        $features = [];

        foreach ((array) Arr::get($this->data, 'FeaturesGroups', []) as $group) {
            foreach ((array) ($group['Features'] ?? []) as $feature) {
                $name = trim((string) Arr::get($feature, 'Feature.Name.Value', ''));
                $value = trim((string) ($feature['PresentationValue'] ?? $feature['Value'] ?? ''));

                if ($name !== '' && $value !== '' && ! isset($features[$name])) {
                    $features[$name] = $value;
                }
            }
        }

        return $features;
    }

    /** One feature by name, case-insensitive. */
    public function feature(string $name): ?string
    {
        foreach ($this->features() as $key => $value) {
            if (mb_strtolower($key) === mb_strtolower(trim($name))) {
                return $value;
            }
        }

        return null;
    }

    private function text(string $path): ?string
    {
        $value = Arr::get($this->data, $path);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
