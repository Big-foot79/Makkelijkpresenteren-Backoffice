<?php

namespace App\Suppliers\Feeds;

use App\Models\JobRun;
use App\Suppliers\Files\RemoteFiles;
use App\Suppliers\Writers\StockWriter;
use App\Support\Parse;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use XMLReader;

/**
 * Audiobizz: one XML price list behind a link with a key (stored encrypted in the supplier's
 * password field). The link is slow, so it is read once a month.
 *
 * Per <Artikel>: Nettoprijs minus Extrakorting (%) = Inkoopprijs, what we pay; Verkoopadvies is the
 * advice price (often empty). EANofBarcode sometimes holds an article code instead of an EAN: only
 * real EANs count. EOL=1 becomes status "eol". OpIsOp=1 (sold while stock lasts, not restocked) is
 * skipped entirely: those articles are not wanted in the backoffice.
 */
class AudiobizzFeed extends Feed
{
    /** Audiobizz's placeholder for "no date known". */
    private const NO_DATE = '2099';

    public function kinds(): array
    {
        return ['full'];
    }

    protected function defaultSchedule(): array
    {
        return ['full' => '0 4 1 * *']; // the 1st of every month, 04:00
    }

    /** Fetches the list to a local file; the link can take minutes. */
    public function download(): string
    {
        $url = (string) $this->supplier->password;

        if (! str_starts_with($url, 'https://')) {
            throw new RuntimeException('Vul bij Audiobizz onder Verbinding de volledige link (https://…, met sleutel) in.');
        }

        $path = 'imports/audiobizz/'.now()->format('Ymd-His').'.xml';
        Storage::disk('local')->makeDirectory('imports/audiobizz');
        $full = Storage::disk('local')->path($path);

        $response = Http::timeout(600)->connectTimeout(30)->retry(2, 5000, throw: false)->sink($full)->get($url);

        if ($response->failed()) {
            @unlink($full);

            throw new RuntimeException("Audiobizz gaf fout {$response->status()} bij het ophalen van de prijslijst.");
        }

        $head = (string) file_get_contents($full, length: 200);

        if (! str_contains($head, '<audiobizz')) {
            @unlink($full);

            throw new RuntimeException('Audiobizz stuurde geen prijslijst terug (sleutel verlopen of link gewijzigd?).');
        }

        return $full;
    }

    protected function importKind(string $kind, JobRun $run, RemoteFiles $files): string
    {
        $path = $this->download();
        $run->info(sprintf('Prijslijst opgehaald (%s kB)', number_format(filesize($path) / 1024, 0, ',', '.')));

        $items = $this->items($run);

        try {
            $stock = $this->withStock($run, now(), function (StockWriter $stock) use ($path, $items) {
                foreach (self::articles($path) as $a) {
                    // "Op = op": not restocked, not wanted in the backoffice.
                    if (($a['OpIsOp'] ?? '0') === '1') {
                        continue;
                    }

                    $sku = $a['Artikelnr'] ?? null;
                    $brand = Parse::text($a['Merk'] ?? null, 100);
                    $eol = ($a['EOL'] ?? '0') === '1';

                    $items->add([
                        'sku' => $sku,
                        'description' => Parse::description($a['Omschrijving'] ?? null, 500),
                        'ean' => Parse::ean($a['EANofBarcode'] ?? null),
                        'mpn' => Parse::text($a['Fabrikantcode'] ?? null, 64),
                        'brand' => $brand === 'Stock Clearance' ? null : $brand,
                        'category' => Parse::text($a['Artikelgroep'] ?? null, 150),
                        'net_price' => Parse::decimal($a['Inkoopprijs'] ?? null),
                        'msrp' => Parse::decimal($a['Verkoopadvies'] ?? null),
                        'currency' => 'EUR',
                        'status' => $eol ? 'eol' : null,
                    ]);

                    $stock->add([
                        'sku' => $sku,
                        'quantity' => Parse::int($a['Voorraad'] ?? null, 0),
                        'next_date' => self::expected($a['Verwacht'] ?? null),
                    ]);
                }
            });
        } finally {
            @unlink($path);
        }

        return $items->finish().', '.$stock;
    }

    /**
     * Streams the <Artikel> elements as tag => text, without loading the whole file.
     *
     * @return \Generator<int, array<string, string>>
     */
    public static function articles(string $path): \Generator
    {
        $reader = new XMLReader;

        if (! $reader->open($path, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new RuntimeException('De Audiobizz-prijslijst is geen leesbare XML.');
        }

        try {
            while ($reader->read()) {
                if ($reader->nodeType !== XMLReader::ELEMENT || $reader->name !== 'Artikel') {
                    continue;
                }

                $node = simplexml_load_string($reader->readOuterXml(), options: LIBXML_NONET);

                if ($node === false) {
                    continue;
                }

                $row = [];
                foreach ($node->children() as $child) {
                    $row[$child->getName()] = trim((string) $child);
                }

                yield $row;
            }
        } finally {
            $reader->close();
        }
    }

    /** "11-12-2026" or "11/12/2026"; "31/12/2099" means unknown. */
    private static function expected(?string $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '' || str_contains($value, self::NO_DATE)) {
            return null;
        }

        $date = Parse::date(str_replace('/', '-', $value), 'd-m-Y');

        return $date?->toDateString();
    }
}
