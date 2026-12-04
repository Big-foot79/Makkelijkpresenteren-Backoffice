<?php

namespace App\Pricing;

use App\Models\BidLine;
use Illuminate\Support\Collection;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/** The kick-back claim as an Excel file: one row per ordered bid line. */
class KickBackExport
{
    public const HEADERS = ['Leverancier', 'Quotenummer', 'Eindklant', 'Onze order', 'Besteld op', 'Fabrikant', 'Artikelnummer', 'EAN', 'Omschrijving',
        'Aantal', 'Distributieprijs', 'Bidprijs', 'Kick-back per stuk', 'Kick-back totaal'];

    /** @param  Collection<int, BidLine>  $lines  Writes to a temporary file and returns its path. */
    public function write(Collection $lines): string
    {
        $path = tempnam(sys_get_temp_dir(), 'kickback').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(self::HEADERS));

        foreach ($lines->sortBy(fn (BidLine $l) => [$l->bid->supplier?->name, $l->ordered_at?->toDateString(), $l->bid->number]) as $l) {
            $writer->addRow(Row::fromValues([
                $l->bid->supplier?->name,
                $l->bid->number,
                $l->bid->end_customer,
                $l->bid->woo_order_number,
                $l->ordered_at?->format('d-m-Y'),
                $l->bid->brand,
                $l->mpn ?? $l->product?->sku,
                $l->ean,
                $l->product?->name ?? $l->description,
                (int) $l->quantity_ordered,
                $l->distributor_price !== null ? (float) $l->distributor_price : null,
                (float) $l->unit_price,
                $l->kickBack(),
                $l->kickBackTotal(),
            ]));
        }

        $writer->addRow(Row::fromValues(['Totaal', '', '', '', '', '', '', '', '', (int) $lines->sum('quantity_ordered'), null, null, null, round($lines->sum(fn (BidLine $l) => $l->kickBackTotal() ?? 0), 2)]));
        $writer->close();

        return $path;
    }
}
