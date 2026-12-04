<?php

namespace App\Shop;

use App\Enums\TaskKind;
use App\Enums\TaskStatus;
use App\Models\JobRun;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\Setting;
use App\Models\SupplierItem;
use App\Models\Task;
use App\Suppliers\SupplierEanMatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Product lifecycle (decision 27 Nov 2026): nothing is deleted.
 *  - check(): daily, finds shop products no supplier carries any more (or only as end of life),
 *    and after N days proposes to phase them out. One task lists all proposals.
 *  - phaseOut(): phase A. Hidden from catalogue and search; the page stays with "Niet meer leverbaar"
 *    and a link to the successor; orderable while a supplier still has stock.
 *  - archive(): phase B. The page redirects (301) to the successor or the category (bridge plugin).
 *  - reactivate(): back to normal.
 * Every change to the shop happens only after a person chose it.
 */
class Lifecycle
{
    public const STATES = [
        'phasing_out' => 'Uitgefaseerd',
        'archived' => 'Gearchiveerd',
    ];

    private const EOL = ['eol', 'eol_with_follower', 'not_deliverable'];

    public function __construct(private readonly ?WooClient $client = null) {}

    public function check(JobRun $run): string
    {
        $days = (int) Setting::read('lifecycle.days_before_proposal', 14);
        $assumed = $this->assumedAvailableEans();
        $proposed = 0;
        $cleared = 0;

        Product::query()->whereNotNull('woo_id')->whereNull('lifecycle')->whereNotNull('ean')
            ->chunkById(500, function (Collection $products) use ($assumed, $days, &$proposed, &$cleared) {
                app(SupplierEanMatcher::class)->refresh($products);
                $items = SupplierItem::query()->where('is_listed', true)->whereIn('ean', $products->flatMap(fn (Product $p) => $p->matchEans()))
                    ->get(['ean', 'status', 'follower_sku', 'supplier_id'])->groupBy('ean');

                foreach ($products as $product) {
                    // All EANs of the product: a distributor may list it under another one.
                    $productItems = collect($product->matchEans())->flatMap(fn ($e) => $items->get($e, collect()));
                    $reason = $this->unavailableReason($productItems, collect($product->matchEans())->contains(fn ($e) => isset($assumed[$e])));

                    if ($reason === null) {
                        if ($product->unavailable_since || $product->phase_out_proposed_at) {
                            $product->forceFill(['unavailable_since' => null, 'phase_out_proposed_at' => null, 'phase_out_reason' => null])->saveQuietly();
                            $cleared++;
                        }

                        continue;
                    }

                    $since = $product->unavailable_since ?? today();
                    $changes = ['unavailable_since' => $since];

                    if (! $product->phase_out_proposed_at && $since->lte(today()->subDays($days))) {
                        $changes += ['phase_out_proposed_at' => now(), 'phase_out_reason' => $reason];
                        $changes['successor_id'] = $product->successor_id ?? $this->successorFromSupplier($productItems);
                        $proposed++;
                    }

                    $product->forceFill($changes)->saveQuietly();
                }
            });

        $this->summaryTask();
        $run->info("{$proposed} nieuwe voorstellen om uit te faseren, {$cleared} producten weer leverbaar");

        return "{$proposed} nieuwe voorstellen om uit te faseren, {$cleared} weer leverbaar";
    }

    /** Why the product is no longer available from any supplier, or null. */
    public function unavailableReason(Collection $items, bool $assumedAvailable): ?string
    {
        if ($assumedAvailable) {
            return null;
        }

        if ($items->isEmpty()) {
            return 'Geen enkele leverancier voert dit product nog';
        }

        if ($items->every(fn ($i) => in_array($i->status, self::EOL, true))) {
            return 'Bij alle leveranciers end of life of niet leverbaar';
        }

        return null;
    }

    /** One task that lists how many products wait for a decision; updated, not repeated. */
    public function summaryTask(): void
    {
        $toPhaseOut = Product::query()->whereNull('lifecycle')->whereNotNull('phase_out_proposed_at')->count();
        $toArchive = $this->readyToArchive()->count();

        $task = Task::query()->active()->where('kind', TaskKind::Approval)->where('data->type', 'lifecycle')->first();

        if ($toPhaseOut === 0 && $toArchive === 0) {
            $task?->resolve(TaskStatus::Done, 'Niets meer te beslissen');

            return;
        }

        ($task ?? new Task(['kind' => TaskKind::Approval, 'status' => TaskStatus::Open]))->fill([
            'title' => collect([
                $toPhaseOut ? "{$toPhaseOut} producten voorgesteld om uit te faseren" : null,
                $toArchive ? "{$toArchive} klaar om te archiveren" : null,
            ])->filter()->implode(', '),
            'description' => 'Zie Webshop → Producten, tabblad "Uitfaseren?" en "Archiveren?". Per product kies je Uitfaseren (met eventueel een opvolger), Archiveren of Niet uitfaseren.',
            'data' => ['type' => 'lifecycle', 'phase_out' => $toPhaseOut, 'archive' => $toArchive],
        ])->save();
    }

    /** Phased-out products whose waiting time is over. */
    public function readyToArchive()
    {
        $months = (int) Setting::read('lifecycle.months_before_archive', 6);

        return Product::query()->where('lifecycle', 'phasing_out')->where('lifecycle_changed_at', '<=', now()->subMonths($months));
    }

    public function phaseOut(Product $product, ?int $successorId = null): void
    {
        $successor = $successorId ? Product::find($successorId) : null;

        $this->client()->update("products/{$product->woo_id}", [
            'catalog_visibility' => 'hidden',
            'meta_data' => [
                ['key' => '_mp_phase_out', 'value' => '1'],
                ['key' => '_mp_successor_url', 'value' => $successor?->wooProduct?->permalink ?? ''],
            ],
        ]);

        $product->forceFill([
            'lifecycle' => 'phasing_out',
            'lifecycle_changed_at' => now(),
            'successor_id' => $successor?->id,
            'phase_out_proposed_at' => null,
        ])->save();
    }

    public function archive(Product $product): void
    {
        $successor = $product->successor;

        $this->client()->update("products/{$product->woo_id}", [
            'catalog_visibility' => 'hidden',
            'stock_status' => 'outofstock',
            'meta_data' => [
                ['key' => '_mp_archived', 'value' => '1'],
                // Empty = the plugin redirects to the product's category.
                ['key' => '_mp_redirect_url', 'value' => $successor?->wooProduct?->permalink ?? ''],
            ],
        ]);

        $product->forceFill(['lifecycle' => 'archived', 'lifecycle_changed_at' => now()])->save();
    }

    public function reactivate(Product $product): void
    {
        $this->client()->update("products/{$product->woo_id}", [
            'catalog_visibility' => 'visible',
            'meta_data' => [
                ['key' => '_mp_phase_out', 'value' => ''],
                ['key' => '_mp_archived', 'value' => ''],
                ['key' => '_mp_redirect_url', 'value' => ''],
                ['key' => '_mp_successor_url', 'value' => ''],
            ],
        ]);

        $product->forceFill([
            'lifecycle' => null,
            'lifecycle_changed_at' => now(),
            'unavailable_since' => null,
            'phase_out_proposed_at' => null,
            'phase_out_reason' => null,
        ])->save();
    }

    /** "Not phasing out": the proposal goes away; it comes back only if the product becomes available and then unavailable again. */
    public function dismiss(Product $product): void
    {
        $product->forceFill(['phase_out_proposed_at' => null, 'phase_out_reason' => null, 'unavailable_since' => today()->addYears(10)])->saveQuietly();
    }

    /**
     * A manufacturer's range list against the shop: what of that brand is no longer on it,
     * and what is new on it.
     *
     * @return array{missing: Collection<int, Product>, new: Collection<int, PriceListItem>}
     */
    public function compareRange(PriceList $list): array
    {
        $items = $list->items()->get();
        $brands = $items->pluck('brand')->push($list->brand)->filter()->map(fn ($b) => mb_strtolower($b))->unique()->values();
        $eans = $items->pluck('ean')->filter()->flip();
        $mpns = $items->pluck('mpn')->filter()->map(fn ($m) => mb_strtolower($m))->flip();

        $shop = Product::query()->whereNotNull('woo_id')->whereNull('lifecycle')
            ->whereIn(DB::raw('lower(brand)'), $brands->all())->get();

        $missing = $shop->reject(fn (Product $p) => ($p->ean && isset($eans[$p->ean])) || ($p->sku && isset($mpns[mb_strtolower($p->sku)])));

        $known = Product::query()->whereNotNull('ean')->pluck('ean')->flip();
        $knownSkus = Product::query()->whereNotNull('sku')->pluck('sku')->map(fn ($s) => mb_strtolower($s))->flip();
        $new = $items->filter(fn ($i) => $i->ean && ! isset($known[$i->ean]) && ! ($i->mpn && isset($knownSkus[mb_strtolower($i->mpn)])));

        // On the list, but marked end of life by the manufacturer ("EOL", "EOL `26 Jan").
        $eolItems = $items->filter(fn ($i) => $i->note && preg_match('/(?<![a-z])eol(?![a-z])/i', $i->note));
        $eolEans = $eolItems->pluck('note', 'ean')->filter();
        $eolMpns = $eolItems->filter(fn ($i) => $i->mpn)->mapWithKeys(fn ($i) => [mb_strtolower($i->mpn) => $i->note]);
        // A short model ("TE8612MIS") also covers its variants ("TE8612MIS-B3AG").
        $eolNote = function (Product $p) use ($eolEans, $eolMpns) {
            if ($p->ean && $eolEans->has($p->ean)) {
                return $eolEans->get($p->ean);
            }

            $sku = mb_strtolower((string) $p->sku);

            return $sku === '' ? null : $eolMpns->first(fn ($note, $mpn) => $sku === $mpn || str_starts_with($sku, $mpn.'-'));
        };
        $eol = $shop->filter(fn (Product $p) => $eolNote($p) !== null);
        $eolNotes = $eol->mapWithKeys(fn (Product $p) => [$p->id => $eolNote($p)])->all();

        return ['missing' => $missing->values(), 'new' => $new->values(), 'eol' => $eol->values(), 'eol_notes' => $eolNotes];
    }

    /** Propose the products the manufacturer marks as end of life on a range list. */
    public function proposeEolFromRange(PriceList $list): int
    {
        $count = 0;

        $diff = $this->compareRange($list);

        foreach ($diff['eol'] as $product) {
            if (! $product->phase_out_proposed_at) {
                $product->forceFill(['phase_out_proposed_at' => now(), 'phase_out_reason' => ($list->brand ?: 'Fabrikant').": {$diff['eol_notes'][$product->id]} (lijst {$list->name})"])->saveQuietly();
                $count++;
            }
        }

        $this->summaryTask();

        return $count;
    }

    /** Propose the products that are no longer on a range list. Returns the number proposed. */
    public function proposeFromRange(PriceList $list): int
    {
        $count = 0;

        foreach ($this->compareRange($list)['missing'] as $product) {
            if (! $product->phase_out_proposed_at) {
                $product->forceFill(['phase_out_proposed_at' => now(), 'phase_out_reason' => "Niet meer in assortimentslijst {$list->name}"])->saveQuietly();
                $count++;
            }
        }

        $this->summaryTask();

        return $count;
    }

    private function successorFromSupplier(Collection $items): ?int
    {
        foreach ($items as $item) {
            if ($item->follower_sku) {
                $ean = SupplierItem::query()->where('supplier_id', $item->supplier_id)->where('sku', $item->follower_sku)->value('ean');
                $id = $ean ? Product::query()->where('ean', $ean)->value('id') : null;

                if ($id) {
                    return $id;
                }
            }
        }

        return null;
    }

    /** @return array<string, true> EANs on a current price list that says "assume available" (Midwich) */
    private function assumedAvailableEans(): array
    {
        return DB::table('price_list_items as pi')
            ->join('price_lists as pl', 'pl.id', '=', 'pi.price_list_id')
            ->where('pl.assume_available', true)->where('pl.status', 'imported')
            ->whereNotNull('pi.ean')
            ->where(fn ($q) => $q->whereNull('pl.valid_until')->orWhere('pl.valid_until', '>=', now()->toDateString()))
            ->pluck('pi.ean')->flip()->map(fn () => true)->all();
    }

    private function client(): WooClient
    {
        return $this->client ?? WooClient::make();
    }
}
