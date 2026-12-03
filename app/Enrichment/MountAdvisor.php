<?php

namespace App\Enrichment;

use App\Models\MountSuggestion;
use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * Mount advice: which mounts, stands and trolleys in the backoffice fit a display. Plain arithmetic:
 *  - the display's VESA pattern is one the mount lists, or lies between its minimum and maximum;
 *  - the display (without stand) is not heavier than the mount's maximum load;
 *  - the display's diagonal lies in the mount's screen size range, when the mount gives one.
 * A mount without a VESA pattern or maximum load is never proposed: no guessing.
 */
class MountAdvisor
{
    /** Proposals kept per display. */
    public const PER_DISPLAY = 8;

    /** @return int number of new proposals */
    public function run(?Collection $displays = null): int
    {
        $mounts = Product::query()->whereNotNull('content_status')->get()
            ->map(fn (Product $p) => new ProductFacts($p))
            ->filter(fn (ProductFacts $f) => $f->isMount() && $f->maxLoadKg() !== null && $f->mountVesa()['max'] !== null)
            ->values();

        $displays ??= Product::query()->whereNotNull('content_status')->get();
        $new = 0;

        foreach ($displays as $display) {
            $facts = new ProductFacts($display);

            if (! $facts->isDisplay()) {
                continue;
            }

            $fits = $mounts
                ->map(fn (ProductFacts $mount) => $this->fit($facts, $mount))
                ->filter()
                ->sortByDesc('score')
                ->take(self::PER_DISPLAY);

            foreach ($fits as $fit) {
                $suggestion = MountSuggestion::query()->firstOrNew(['display_id' => $display->id, 'mount_id' => $fit['mount_id']]);

                // A decision (accepted or rejected) is never overwritten; the reason may be refreshed.
                if (! $suggestion->exists) {
                    $new++;
                }

                $suggestion->fill(['reason' => $fit['reason'], 'score' => $fit['score']])->save();
            }
        }

        return $new;
    }

    /** @return array{mount_id: int, reason: string, score: int}|null */
    public function fit(ProductFacts $display, ProductFacts $mount): ?array
    {
        $patterns = $display->vesaPatterns();
        $weight = $display->weightKg();
        $size = $display->diagonalInch();
        $vesa = $mount->mountVesa();
        $load = $mount->maxLoadKg();

        if ($patterns === [] || $weight === null || $load === null || $vesa['max'] === null || $weight > $load) {
            return null;
        }

        $exact = null;
        $inRange = null;

        foreach ($patterns as $p) {
            if (in_array($p, $vesa['list'], true)) {
                $exact = $p;
                break;
            }

            $min = $vesa['min'] ?? [0, 0];

            if ($p[0] >= $min[0] && $p[1] >= $min[1] && $p[0] <= $vesa['max'][0] && $p[1] <= $vesa['max'][1]) {
                $inRange ??= $p;
            }
        }

        $pattern = $exact ?? $inRange;

        if (! $pattern) {
            return null;
        }

        [$minSize, $maxSize] = $mount->sizeRange();

        if ($size !== null && (($minSize !== null && $size < $minSize) || ($maxSize !== null && $size > $maxSize))) {
            return null;
        }

        $reason = sprintf(
            'VESA %d×%d %s; %s kg past binnen max. %s kg%s',
            $pattern[0], $pattern[1],
            $exact ? 'staat in de lijst van de beugel' : sprintf('valt binnen %d×%d t/m %d×%d', ...($vesa['min'] ?? [0, 0]), ...$vesa['max']),
            self::number($weight),
            self::number($load),
            $size !== null && ($minSize !== null || $maxSize !== null) ? sprintf('; %s" binnen %s–%s"', self::number($size), self::number($minSize ?? 0), self::number($maxSize ?? 999)) : '',
        );

        // Exact VESA match, a known size range and a load that is not wildly oversized fit best.
        $score = ($exact ? 50 : 30) + ($minSize !== null || $maxSize !== null ? 20 : 0) + (int) max(0, 30 - ($load / max($weight, 1) - 1) * 10);

        return ['mount_id' => $mount->product->id, 'reason' => $reason, 'score' => $score];
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, ',', '.'), '0'), ',');
    }
}
