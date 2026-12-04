<?php

namespace App\Inbox;

use App\Jobs\ImportPriceList;
use App\Models\BrandTerm;
use App\Models\InboundMail;
use App\Models\PriceList;
use App\Models\Product;
use App\Pricing\PriceListImporter;
use App\Support\Brands;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Phase 5f. A price or range list of a manufacturer in the mailbox becomes a range list in the backoffice
 * and is read in. Which brand: a known brand in the file name or the subject ("Pricelist_LG_Business_…").
 * Proposals to phase out or add still wait for a person (Prijslijsten → the list).
 */
class RangeMailImporter
{
    private const READABLE = ['xlsx', 'ods', 'csv'];

    /** @return list<PriceList> the lists made from this mail */
    public function import(InboundMail $mail): array
    {
        $made = [];
        $notes = [];

        foreach ($mail->attachments ?? [] as $attachment) {
            $extension = Str::lower(pathinfo($attachment['name'], PATHINFO_EXTENSION));

            if ($extension === 'xls') {
                $notes[] = "{$attachment['name']}: oud .xls-formaat; open het in Excel, sla op als .xlsx en lees het in onder Prijslijsten";

                continue;
            }

            if (! in_array($extension, self::READABLE, true) || ! $attachment['path'] || ! Storage::disk('local')->exists($attachment['path'])) {
                continue;
            }

            $brand = self::brand($attachment['name'].' '.$mail->subject);

            if (! $brand) {
                $notes[] = "{$attachment['name']}: merk niet herkend in bestandsnaam of onderwerp";

                continue;
            }

            if (PriceList::query()->where('inbound_mail_id', $mail->id)->where('file_name', $attachment['name'])->exists()) {
                continue;
            }

            $path = 'price-lists/'.Str::uuid().'.'.$extension;
            Storage::disk('local')->copy($attachment['path'], $path);

            $list = PriceList::create([
                'name' => $brand.' – '.Str::limit(pathinfo($attachment['name'], PATHINFO_FILENAME), 120, ''),
                'brand' => $brand,
                'file_path' => $path,
                'file_name' => $attachment['name'],
                'is_range' => true,
                'all_sheets' => true,
                'valid_from' => $mail->received_at->toDateString(),
                'inbound_mail_id' => $mail->id,
            ]);

            $list->update(['header_row' => PriceListImporter::detectHeaderRow($list)]);
            $list->update(['columns' => PriceListImporter::guess(PriceListImporter::headers($list))]);

            $columns = $list->columns ?? [];
            if ((isset($columns['ean']) || isset($columns['mpn'])) && (isset($columns['msrp']) || isset($columns['purchase_price']))) {
                ImportPriceList::dispatch($list->id);
                $notes[] = "{$attachment['name']}: assortimentslijst {$brand}, wordt ingelezen";
            } else {
                $notes[] = "{$attachment['name']}: assortimentslijst {$brand} aangemaakt, maar de kolommen zijn niet herkend; kies ze onder Prijslijsten";
            }

            $made[] = $list;
        }

        $mail->update([
            'kind' => 'range_list',
            'status' => $made ? 'processed' : ($mail->status ?? 'new'),
            'processed_at' => $made ? now() : $mail->processed_at,
            'note' => $notes ? implode("\n", $notes) : 'Geen leesbare prijslijst (.xlsx, .ods of .csv) als bijlage.',
        ]);

        return $made;
    }

    /** A known brand (Merkafspraken, or of a product) as a whole word: "LG" in "Pricelist_LG_Business". */
    public static function brand(string $text): ?string
    {
        $brands = BrandTerm::query()->pluck('brand')
            ->merge(Product::query()->whereNotNull('brand')->distinct()->pluck('brand'))
            ->map(fn ($b) => Brands::canonical($b))->filter()->unique()
            ->sortByDesc(fn ($b) => mb_strlen($b));   // "LG Electronics" before "LG"

        $haystack = mb_strtolower($text);

        return $brands->first(fn ($b) => preg_match('/(?<![\p{L}\p{N}])'.preg_quote(mb_strtolower($b), '/').'(?![\p{L}\p{N}])/u', $haystack));
    }
}
