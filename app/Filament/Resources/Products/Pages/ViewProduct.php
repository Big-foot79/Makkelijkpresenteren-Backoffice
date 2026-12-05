<?php

namespace App\Filament\Resources\Products\Pages;

use App\Enrichment\AiWriter;
use App\Enrichment\ApplicationAdvisor;
use App\Enrichment\SeoCheck;
use App\Filament\Resources\Advices\AdviceResource;
use App\Filament\Resources\ContentProposals\ContentProposalResource;
use App\Filament\Resources\OdooExports\ToOdooActions;
use App\Filament\Resources\OdooTemplates\OdooTemplateResource;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\SupplierItems\SupplierItemResource;
use App\Models\Advice;
use App\Models\BidLine;
use App\Models\ContentProposal;
use App\Models\IcecatSheet;
use App\Models\OdooTemplate;
use App\Models\Product;
use App\Models\SupplierItem;
use App\Pricing\BidMatcher;
use App\Pricing\PurchasePrice;
use App\Shop\ShopSync;
use App\Suppliers\StockAvailability;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;

class ViewProduct extends ViewRecord
{
    protected static string $resource = ProductResource::class;

    public function getTitle(): string
    {
        return collect([$this->record->brand, $this->record->sku ?? $this->record->ean])->filter()->implode(' ') ?: $this->record->name;
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Section::make('Product')
                    ->columnSpan(2)
                    ->columns(2)
                    ->schema([
                        TextEntry::make('name')->label('Naam')->columnSpanFull(),
                        TextEntry::make('brand')->label('Merk')->placeholder('—'),
                        TextEntry::make('sku')->label('SKU')->fontFamily('mono')->copyable()->placeholder('—'),
                        TextEntry::make('odoo')
                            ->label('In Odoo')
                            ->state(fn (Product $record) => $record->odooVariants()->with('template:odoo_id,name')->get()->map(fn ($v) => $v->template?->name ?? $v->name)->unique()->implode(', ') ?: null)
                            ->placeholder('niet gevonden op barcode')
                            ->url(fn (Product $record) => ($v = $record->odooVariants()->first()) ? OdooTemplateResource::getUrl('view', ['record' => OdooTemplate::where('odoo_id', $v->odoo_template_id)->value('id')]) : null)
                            ->visible(fn () => OdooTemplate::query()->exists()),
                        TextEntry::make('ean')
                            ->label('EAN')
                            ->fontFamily('mono')
                            ->copyable()
                            ->helperText(fn (Product $record) => match (true) {
                                $record->ean === null && $record->no_ean_reason !== null => 'Bewust zonder EAN: '.(Product::NO_EAN_REASONS[$record->no_ean_reason] ?? $record->no_ean_reason).'. Gekoppeld op SKU, beschikbaarheid blijft "Leverbaar".',
                                $record->ean === null => null,
                                (bool) $record->supplier_eans => 'Bij leveranciers ook als: '.implode(', ', $record->supplier_eans).' (zelfde artikelnummer en merk). Klik voor alle leveranciersartikelen met deze EAN.',
                                default => 'Klik voor alle leveranciersartikelen met deze EAN.',
                            })
                            ->placeholder('—')
                            ->url(fn (Product $record) => $record->ean ? SupplierItemResource::getUrl('index', ['tableSearch' => $record->ean]) : null),
                        TextEntry::make('status')->label('Publicatie')->formatStateUsing(fn (?string $state) => Product::STATUSES[$state] ?? $state),
                    ]),
                Section::make('Prijs')
                    ->schema([
                        TextEntry::make('webshop_price')->label('Webshopprijs (excl. btw)')->money('EUR', locale: 'nl')->placeholder('—'),
                        TextEntry::make('sale_price')->label('Actieprijs')->money('EUR', locale: 'nl')->placeholder('geen'),
                        TextEntry::make('expected')
                            ->label('Verwachte inkoop')
                            ->state(fn (Product $record) => ($p = ProductResource::purchase($record)) && $p['expected'] !== null
                                ? '€ '.number_format($p['expected'], 2, ',', '.') : null)
                            ->helperText(fn (Product $record) => ProductResource::purchase($record)['label'] ?? null)
                            ->placeholder('—'),
                        TextEntry::make('purchase_options')
                            ->label('Opties')
                            ->state(fn (Product $record) => self::purchaseOptions($record))
                            ->html()
                            ->placeholder('Geen inkoopprijs bekend'),
                        TextEntry::make('bids')
                            ->label('Geldige bids')
                            ->state(function (Product $record) {
                                $price = (float) ($record->sale_price ?? $record->webshop_price);

                                return app(BidMatcher::class)->validLines($record)->map(fn (BidLine $l) => e($l->bid->end_customer).': € '.number_format((float) $l->unit_price, 2, ',', '.')
                                    .' vanaf '.$l->min_quantity.' st., '.e($l->bid->supplier?->name ?? '?').', tot '.($l->bid->valid_until?->format('d-m-Y') ?? '—')
                                    .($price > 0 ? ' · marge '.number_format(PurchasePrice::marginPercent($price, (float) $l->unit_price), 1, ',', '.').'%' : ''))
                                    ->implode('<br>') ?: null;
                            })
                            ->html()
                            ->helperText('Alleen voor die eindklant; telt niet mee in de verwachte inkoop.')
                            ->visible(fn (Product $record) => $record->bidLines()->exists()),
                        TextEntry::make('margin')
                            ->label('Marge')
                            ->state(function (Product $record) {
                                $cost = ProductResource::purchase($record)['expected'] ?? null;
                                $price = (float) ($record->sale_price ?? $record->webshop_price);

                                return $cost !== null && $price > 0
                                    ? '€ '.number_format($price - $cost, 2, ',', '.').' ('.number_format(PurchasePrice::marginPercent($price, $cost), 1, ',', '.').'%)'
                                    : null;
                            })
                            ->placeholder('—'),
                    ]),
                Section::make('Inhoud')
                    ->columnSpan(2)
                    ->columns(2)
                    ->schema([
                        TextEntry::make('content_status')
                            ->label('Status')
                            ->badge()
                            ->formatStateUsing(fn (?string $state) => Product::CONTENT_STATUSES[$state] ?? 'Nog niet overgenomen uit de webshop')
                            ->color(fn (?string $state) => ['published' => 'success', 'concept' => 'warning'][$state] ?? 'gray')
                            ->placeholder('Nog niet overgenomen uit de webshop'),
                        TextEntry::make('content_published_at')->label('Laatst gepubliceerd')->since()->placeholder('—'),
                        TextEntry::make('lifecycle')
                            ->label('Levenscyclus')
                            ->state(fn (Product $record) => match (true) {
                                $record->lifecycle === 'archived' => 'Gearchiveerd sinds '.$record->lifecycle_changed_at?->format('d-m-Y').($record->successor ? '; doorverwijzing naar '.$record->successor->name : '; doorverwijzing naar de categorie'),
                                $record->lifecycle === 'phasing_out' => 'Uitgefaseerd sinds '.$record->lifecycle_changed_at?->format('d-m-Y').($record->successor ? '; opvolger '.$record->successor->name : ''),
                                $record->phase_out_proposed_at !== null => 'Voorstel om uit te faseren: '.$record->phase_out_reason,
                                $record->unavailable_since !== null && $record->unavailable_since->isPast() => 'Bij geen leverancier meer leverbaar sinds '.$record->unavailable_since->format('d-m-Y'),
                                default => 'Actief',
                            })
                            ->color(fn (Product $record) => $record->phase_out_proposed_at || $record->lifecycle ? 'warning' : null)
                            ->columnSpanFull(),
                        TextEntry::make('images')
                            ->label('Afbeeldingen')
                            ->columnSpanFull()
                            ->state(fn (Product $record) => $record->images
                                ? new HtmlString(collect($record->images)->take(6)->map(fn ($i) => '<img src="'.e($i['src'] ?? '').'" alt="" style="height:64px;width:64px;object-fit:contain;display:inline-block;margin-right:6px;border:1px solid #eee;border-radius:4px">')->implode(''))
                                : null)
                            ->placeholder('Geen afbeeldingen'),
                        TextEntry::make('short_description')->label('Korte omschrijving')->html()->columnSpanFull()->placeholder('—'),
                        TextEntry::make('seo')
                            ->label('SEO')
                            ->columnSpanFull()
                            ->state(fn (Product $record) => new HtmlString(
                                '<b>'.e($record->seo_title ?: '(geen SEO-titel)').'</b><br>'.e($record->seo_description ?: '(geen metabeschrijving)')
                                .($record->focus_keyword ? '<br><span class="text-gray-500">Focus: '.e($record->focus_keyword).'</span>' : '')
                            )),
                        TextEntry::make('seo_score')
                            ->label('SEO-indicatie')
                            ->columnSpanFull()
                            ->state(fn (Product $record) => $record->seo_score === null ? null : new HtmlString(
                                '<b>'.$record->seo_score.'/100 · '.SeoCheck::RATINGS[SeoCheck::rating($record->seo_score)].'</b>'
                                .'<ul style="margin-top:.25rem">'.collect($record->seo_checks ?? [])
                                    ->sortBy(fn ($c) => ['bad' => 0, 'ok' => 1, 'good' => 2][$c['status']])
                                    ->map(fn ($c) => '<li><span style="color:'.['good' => '#16a34a', 'ok' => '#d97706', 'bad' => '#dc2626'][$c['status']].'">●</span> <b>'.e($c['label']).':</b> '.e($c['detail']).'</li>')
                                    ->implode('').'</ul>'))
                            ->placeholder('Nog niet berekend'),
                        TextEntry::make('advice')
                            ->label('Ons advies')
                            ->columnSpanFull()
                            ->state(fn (Product $record) => ($advices = Advice::forShop($record)) ? new HtmlString(collect($advices)->map(fn ($a) => '<div style="border-left:3px solid #d97706;padding-left:.75rem;margin-bottom:.75rem"><b>'.e($a['heading']).'</b>'.$a['body']
                                .($a['author'] ? '<div style="opacity:.7">— '.e(collect([$a['author'], $a['role']])->filter()->implode(', ')).'</div>' : '').'</div>')->implode('')) : null)
                            ->placeholder('Nog geen advies. De basis komt uit AI; het advies schrijf je zelf (knop "Ons advies").'),
                        TextEntry::make('text_template')
                            ->label('Tekstopbouw')
                            ->state(fn (Product $record) => app(AiWriter::class)->template($record)?->name ?? 'Standaard (geen sjabloon past)'),
                        TextEntry::make('manufacturer_url')
                            ->label('Fabrikantpagina')
                            ->url(fn (Product $record) => $record->manufacturer_url, shouldOpenInNewTab: true)
                            ->limit(60)
                            ->placeholder(fn (Product $record) => $record->manufacturer_checked_at ? 'Niet gevonden' : '—'),
                        TextEntry::make('applications')
                            ->label('Geschikt voor')
                            ->state(fn (Product $record) => collect($record->applications ?? [])
                                ->reject(fn ($a) => $a['status'] === 'rejected')
                                ->map(fn ($a, $k) => (ApplicationAdvisor::APPLICATIONS[$k] ?? $k).($a['status'] === 'proposed' ? ' (voorstel)' : ''))
                                ->implode(', ') ?: null)
                            ->placeholder('—'),
                        TextEntry::make('specs_count')
                            ->label('Specificaties')
                            ->state(fn (Product $record) => count($record->specifications ?? []).' specificaties, '.count($record->categories ?? []).' categorieën'),
                    ]),
                Section::make('Icecat')
                    ->columnSpanFull()
                    ->collapsible()
                    ->collapsed()
                    ->visible(fn (Product $record) => $record->ean && IcecatSheet::query()->where('ean', $record->ean)->exists())
                    ->schema([
                        TextEntry::make('icecat_status')
                            ->label('Gevonden')
                            ->state(function (Product $record) {
                                $sheet = IcecatSheet::query()->where('ean', $record->ean)->first();

                                return match ($sheet?->status) {
                                    'ok' => "{$sheet->title} · {$sheet->category} · opgehaald ".$sheet->fetched_at->diffForHumans(),
                                    'not_found' => 'Niet gevonden bij Icecat (opgevraagd '.$sheet->fetched_at->diffForHumans().')',
                                    'full_only' => 'Alleen in Full Icecat (betaald); niet in Open Icecat',
                                    default => 'Fout: '.$sheet?->message,
                                };
                            }),
                        TextEntry::make('icecat_features')
                            ->label('Alle Icecat-kenmerken')
                            ->helperText('Gebruik deze namen in de attributenmapping (Webshop → Attributenmapping).')
                            ->state(function (Product $record) {
                                $features = IcecatSheet::query()->where('ean', $record->ean)->first()?->read()?->features() ?? [];

                                return $features ? new HtmlString('<table class="text-sm">'.collect($features)
                                    ->map(fn ($v, $n) => '<tr><td class="pr-6 text-gray-500">'.e($n).'</td><td>'.e($v).'</td></tr>')->implode('').'</table>') : null;
                            })
                            ->placeholder('—'),
                    ]),
                Section::make('Beschikbaarheid')
                    ->columnSpan(2)
                    ->schema([
                        TextEntry::make('availability')
                            ->label('Beschikbaarheid')
                            // Calculated now, so it always matches the lines below; the sync stores it for the shop.
                            ->state(fn (Product $record) => app(StockAvailability::class)->forProduct($record)['status'] ?? 'unknown')
                            ->badge()
                            ->formatStateUsing(fn (?string $state) => StockAvailability::STATUS_LABELS[$state] ?? 'Onbekend')
                            ->color(fn (?string $state) => ProductResource::AVAILABILITY_COLORS[$state] ?? 'gray')
                            ->helperText(fn (Product $record, ?string $state) => $record->availability && $record->availability !== $state
                                ? 'In de webshop nog: '.(StockAvailability::STATUS_LABELS[$record->availability] ?? $record->availability).'; wordt bij de volgende sync bijgewerkt.'
                                : null),
                        TextEntry::make('suppliers')
                            ->label('Per leverancier')
                            ->state(fn (Product $record) => self::supplierLines($record))
                            ->html(),
                    ]),
                Section::make('Webshop')
                    ->schema([
                        TextEntry::make('woo_id')
                            ->label('WooCommerce-id')
                            ->placeholder('niet gekoppeld')
                            ->url(fn (Product $record) => $record->wooProduct?->adminUrl(), shouldOpenInNewTab: true),
                        TextEntry::make('shop_now')
                            ->label('Nu in de webshop')
                            ->state(fn (Product $record) => $record->wooProduct
                                ? collect(app(ShopSync::class)->mirrorState($record->wooProduct))
                                    ->only(['regular_price', 'sale_price', 'stock_status', '_mp_stock_label'])
                                    ->map(fn ($v, $k) => e(ShopSync::FIELD_LABELS[$k] ?? $k).': '.($v === '' || $v === null ? 'leeg' : e($v)))
                                    ->implode('<br>')
                                : null)
                            ->html()
                            ->placeholder('—'),
                        TextEntry::make('woo_synced_at')->label('Laatst bijgewerkt')->since()->placeholder('nog niet'),
                    ]),
            ]);
    }

    private static function purchaseOptions(Product $record): ?HtmlString
    {
        $p = ProductResource::purchase($record);

        if (! $p || $p['expected'] === null) {
            return null;
        }

        $euro = fn (float $v) => '€ '.number_format($v, 2, ',', '.');
        $lines = [];

        if ($p['bid']) {
            $lines['bid'] = 'Prijslijst: '.$euro($p['bid']['price']).' ('.e($p['bid']['price_list']).')';
        }

        if ($p['discount']) {
            $d = $p['discount'];
            $lines['discount'] = 'Merkkorting: '.$euro($d['price']).' (adviesprijs '.$euro($d['msrp']).' van '.e($d['msrp_from']).' − '.$d['percent'].'%)';
        }

        $html = collect($lines)->map(fn ($line, $key) => $key === $p['source'] ? "<b>{$line}</b>" : $line);

        // Every distributor's price-list price, cheapest first.
        foreach ($p['lists'] ?? [] as $i => $l) {
            $line = 'Distributeur: '.$euro($l['price']).' bij '.e($l['supplier']);
            $html->push($i === 0 && $p['source'] === 'list' ? "<b>{$line}</b>" : $line);
        }

        return new HtmlString($html->implode('<br>'));
    }

    private static function supplierLines(Product $record): ?HtmlString
    {
        if ($record->matchEans() === []) {
            return null;
        }

        $a = app(StockAvailability::class)->forProduct($record);
        $reasons = ['snapshot' => 'maandelijkse lijst, telt niet mee', 'no_list' => 'nog geen voorraadlijst', 'stale' => 'voorraadlijst te oud', 'not_in_list' => 'niet in voorraadlijst'];

        $lines = collect($a['suppliers'] ?? [])->map(fn (array $s) => e($s['supplier']).' ('.e($s['sku']).'): '
            .($s['counts'] ? '<b>'.$s['quantity'].'</b>'.($s['next_date'] ? ', verwacht '.e($s['next_date']) : '') : '<span class="text-gray-500">'.($reasons[$s['reason']] ?? '—').'</span>'));

        // Articles with this EAN that a supplier no longer lists do not count; say so instead of hiding them.
        $delisted = SupplierItem::query()->with('supplier:id,name')->where('ean', $record->ean)->where('is_listed', false)->get()
            ->map(fn (SupplierItem $i) => e($i->supplier->name).' ('.e($i->sku).'): <span class="text-gray-500">niet meer in catalogus</span>');
        $lines = $lines->concat($delisted);

        if (($a['status'] ?? null) === 'available') {
            $lines->push(e($a['best_supplier']).': <b>leverbaar</b> <span class="text-gray-500">(geen voorraadgegevens; prijslijst gaat uit van leverbaar)</span>');
        }

        return $lines->isEmpty()
            ? new HtmlString('Geen leverancier voert deze EAN. Staat het artikel er wel, maar zonder of met een andere EAN? Dan koppelt het via het fabrikantnummer zodra dat gelijk is aan de SKU in de shop.')
            : new HtmlString($lines->implode('<br>'));
    }

    /** Link an existing advice (a series) or write one for this product. */
    private function adviceAction(): Action
    {
        return Action::make('advice')
            ->label('Ons advies')
            ->icon(Heroicon::OutlinedChatBubbleLeftRight)
            ->color('gray')
            ->modalWidth('3xl')
            ->modalDescription('Waarom raden jullie dit product aan, voor welk doel, en waarvoor juist niet? In je eigen woorden; de AI schrijft dit niet.')
            ->schema(fn (Product $record) => [
                Radio::make('mode')
                    ->label('')
                    ->options(['existing' => 'Bestaand advies koppelen (bijv. voor de hele serie)', 'new' => 'Nieuw advies schrijven'])
                    ->default(Advice::exists() ? 'existing' : 'new')
                    ->live(),
                Select::make('advice_ids')
                    ->label('Advies')
                    ->multiple()
                    ->searchable()
                    ->options(fn () => Advice::query()->orderBy('title')->pluck('title', 'id'))
                    ->default($record->advices()->pluck('advices.id')->all())
                    ->visible(fn ($get) => $get('mode') === 'existing'),
                Group::make(AdviceResource::fields())
                    ->visible(fn ($get) => $get('mode') === 'new'),
            ])
            ->fillForm(fn (Product $record) => [
                'title' => $record->name,
                'application' => collect($record->applications ?? [])->filter(fn ($a) => $a['status'] === 'confirmed')->keys()->first(),
            ])
            ->action(function (Product $record, array $data) {
                if ($data['mode'] === 'new') {
                    $advice = Advice::create(collect($data)->only(['title', 'application', 'body', 'author_name', 'author_role'])->all() + ['created_by_user_id' => auth()->id()]);
                    $advice->products()->attach($record->id);
                } else {
                    $record->advices()->sync($data['advice_ids'] ?? []);
                }

                Advice::touchProducts([$record->id]);
                Notification::make()->title('Advies opgeslagen')->body('Het product is een concept; het advies gaat mee bij het publiceren.')->success()->send();
            });
    }

    /** All open AI proposals of this product, old next to new, taken over in one go. */
    private function proposalsAction(): Action
    {
        $open = fn (Product $record) => $record->contentProposals()->open()->orderBy('id')->get();

        return Action::make('proposals')
            ->label(fn (Product $record) => 'AI-voorstellen ('.$record->contentProposals()->open()->count().')')
            ->icon(Heroicon::OutlinedSparkles)
            ->color('warning')
            ->visible(fn (Product $record) => $record->contentProposals()->open()->exists())
            ->modalHeading('AI-voorstellen')
            ->modalDescription('Links wat er nu staat, rechts het voorstel. Overnemen maakt een concept; publiceren doe je daarna.')
            ->modalWidth('6xl')
            ->modalContent(fn (Product $record) => new HtmlString($open($record)
                ->map(fn (ContentProposal $p) => ContentProposalResource::compare($p)->toHtml())
                ->implode('<hr style="margin:1.25rem 0;opacity:.3">')))
            ->modalSubmitActionLabel('Alles overnemen')
            ->extraModalFooterActions(fn (Action $action) => [
                $action->makeModalSubmitAction('reject_all', ['reject' => true])->label('Alles laten staan')->color('gray'),
            ])
            ->action(function (Product $record, array $arguments) use ($open) {
                ContentProposalResource::decide($open($record), ! ($arguments['reject'] ?? false));
                $this->refreshFormData(['description', 'short_description', 'seo_title', 'seo_description', 'focus_keyword', 'content_status']);
            });
    }

    protected function getHeaderActions(): array
    {
        return [
            ProductResource::publishAction(),
            ProductResource::enrichAction(),
            ProductResource::writeTextsAction(),
            ProductResource::smartEnrichAction(),
            ProductResource::applicationsAction(),
            $this->proposalsAction(),
            $this->adviceAction(),
            EditAction::make()->label('Bewerken'),
            ActionGroup::make([
                ToOdooActions::product(),
                ProductResource::phaseOutAction(),
                ProductResource::dismissPhaseOutAction(),
                ProductResource::archiveAction(),
                ProductResource::reactivateAction(),
            ])->label('Levenscyclus')->button()->color('gray')->icon(Heroicon::OutlinedArchiveBox),
            DeleteAction::make()
                ->label('Concept verwijderen')
                ->modalDescription('Dit product staat nog niet in de webshop. Het verdwijnt uit de backoffice; het leveranciersartikel blijft gewoon bestaan.'),
            Action::make('open_shop')
                ->label('In de webshop')
                ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                ->color('gray')
                ->visible(fn (Product $record) => filled($record->wooProduct?->permalink))
                ->url(fn (Product $record) => $record->wooProduct?->permalink, shouldOpenInNewTab: true),
        ];
    }
}
