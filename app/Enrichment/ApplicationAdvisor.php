<?php

namespace App\Enrichment;

use App\Models\Product;

/**
 * "Geschikt voor": what a product is meant for, derived from its specifications with fixed rules,
 * each with the reason. A proposal is shown until someone confirms or rejects it; only confirmed
 * applications go to the shop (as the attribute "Geschikt voor").
 */
class ApplicationAdvisor
{
    public const APPLICATIONS = [
        'signage' => 'Digital signage',
        'education' => 'Digitaal schoolbord',
        'meeting' => 'Vergaderruimte',
        'presentation' => 'Presentatie',
    ];

    public const ATTRIBUTE = 'Geschikt voor';

    /** @return array<string, string> key => reason */
    public function propose(Product $product): array
    {
        $f = new ProductFacts($product);
        $cat = $f->category();
        $text = $f->text();
        $size = $f->diagonalInch();
        $touch = self::yes($f->find('touchscreen', 'aanraakscherm')) || str_contains($cat, 'touch') || str_contains($cat, 'interactie');
        $brightness = (int) preg_replace('/\D.*/', '', (string) $f->find('helderheid (typisch)', 'helderheid'));
        $reasons = [];

        // Digital signage: made for long hours, bright, or sold as signage.
        $signage = array_filter([
            preg_match('/24\s*\/\s*7|24 uur/u', $text.' '.$f->find('bedrijfsuren', 'gebruiksduur')) ? '24/7-gebruik' : null,
            $brightness >= 450 ? "helderheid {$brightness} cd/m²" : null,
            $f->has('ops-slot', 'ops slot') || str_contains($text, 'ops-slot') ? 'OPS-slot' : null,
            str_contains($cat, 'signage') || str_contains($cat, 'bewegwijzering') ? 'categorie digital signage' : null,
            self::yes($f->find('staande stand', 'portretmodus', 'portrait')) ? 'staand te gebruiken' : null,
        ]);
        if (count($signage) >= 2 || (count($signage) === 1 && str_starts_with(reset($signage), 'categorie'))) {
            $reasons['signage'] = implode(', ', $signage);
        }

        // Digital school board: large interactive touch display.
        if (($touch && $size !== null && $size >= 65) || str_contains($cat, 'interactieve whiteboard') || str_contains($text, 'google edla')) {
            $reasons['education'] = implode(', ', array_filter([
                $touch ? 'touchscreen' : null,
                $size ? self::inch($size).' beeld' : null,
                str_contains($text, 'google edla') ? 'Google EDLA' : null,
                str_contains($cat, 'interactieve whiteboard') ? 'categorie interactieve whiteboards' : null,
            ]));
        }

        // Meeting room: video conferencing gear, or a touch display for meetings.
        $meeting = array_filter([
            str_contains($cat, 'videoconferen') || str_contains($cat, 'conferentie') ? 'categorie videoconferencing' : null,
            preg_match('/microsoft teams|zoom rooms|teams rooms/u', $text) ? 'gecertificeerd voor Teams of Zoom' : null,
            str_contains($cat, 'speakerphone') || str_contains($cat, 'luidsprekertelefoon') ? 'speakerphone' : null,
            self::yes($f->find('ingebouwde camera')) ? 'ingebouwde camera' : null,
        ]);
        if ($meeting !== []) {
            $reasons['meeting'] = implode(', ', $meeting);
        }

        // Presentation: projectors and wireless presentation systems.
        if (str_contains($cat, 'projector') || str_contains($cat, 'beamer') || preg_match('/draadloze presentatie|clickshare|wireless presentation/u', $text)) {
            $reasons['presentation'] = str_contains($cat, 'projector') || str_contains($cat, 'beamer') ? 'projector' : 'draadloos presenteren';
        }

        return $reasons;
    }

    /** Store new proposals; confirmed and rejected ones stay as they are. Returns the number of new proposals. */
    public function apply(Product $product): int
    {
        $current = $product->applications ?? [];
        $new = 0;

        foreach ($this->propose($product) as $key => $reason) {
            if (! isset($current[$key])) {
                $current[$key] = ['status' => 'proposed', 'reason' => $reason];
                $new++;
            } elseif ($current[$key]['status'] === 'proposed') {
                $current[$key]['reason'] = $reason;
            }
        }

        if ($current !== ($product->applications ?? [])) {
            $product->forceFill(['applications' => $current])->saveQuietly();
        }

        return $new;
    }

    /**
     * Confirm or reject proposals; the confirmed ones become the "Geschikt voor" attribute
     * (content becomes a concept, to be published).
     *
     * @param  list<string>  $confirmed  keys
     */
    public function decide(Product $product, array $confirmed): void
    {
        $applications = $product->applications ?? [];

        foreach ($applications as $key => $item) {
            $applications[$key]['status'] = in_array($key, $confirmed, true) ? 'confirmed' : 'rejected';
        }

        foreach ($confirmed as $key) {
            $applications[$key] ??= ['status' => 'confirmed', 'reason' => 'met de hand gekozen'];
        }

        $labels = collect($applications)->filter(fn ($a) => $a['status'] === 'confirmed')
            ->keys()->map(fn ($k) => self::APPLICATIONS[$k] ?? $k)->values()->all();

        $specs = collect($product->specifications ?? [])->reject(fn ($s) => mb_strtolower($s['name'] ?? '') === mb_strtolower(self::ATTRIBUTE))->values()->all();

        if ($labels !== []) {
            $specs[] = ['id' => 0, 'name' => self::ATTRIBUTE, 'options' => $labels, 'visible' => true];
        }

        $product->forceFill(['applications' => $applications])->saveQuietly();
        $product->update(['specifications' => $specs]);
    }

    private static function yes(?string $value): bool
    {
        return in_array(mb_strtolower(trim((string) $value)), ['ja', 'yes', 'y', '1', 'true'], true);
    }

    private static function inch(float $size): string
    {
        return rtrim(rtrim(number_format($size, 1, ',', ''), '0'), ',').'"';
    }
}
