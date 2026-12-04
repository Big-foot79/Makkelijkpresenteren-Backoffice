<?php

namespace App\Filament\Resources\Bids;

use App\Enums\TaskStatus;
use App\Models\Bid;
use App\Models\BidLine;
use App\Models\BidRequest;
use App\Models\Task;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/** "Besteld": record what was ordered against a bid; the base for the kick-back claim (5e). */
class BidActions
{
    private static function bid(Model $record): ?Bid
    {
        return $record instanceof Bid ? $record : ($record instanceof Task && $record->subject_type === (new Bid)->getMorphClass() ? Bid::find($record->subject_id) : null);
    }

    public static function ordered(): Action
    {
        return Action::make('bid_ordered')
            ->label('Besteld')
            ->icon(Heroicon::OutlinedShoppingCart)
            ->color('success')
            ->visible(fn (Model $record) => in_array(self::bid($record)?->status, ['active', 'ordered'], true))
            ->modalHeading(fn (Model $record) => 'Besteld met bid '.self::bid($record)?->number)
            ->modalDescription('Aantallen per artikel zoals besteld bij de leverancier. Dit komt in het kick-back-overzicht.')
            ->fillForm(function (Model $record) {
                $bid = self::bid($record);
                $requested = collect(BidRequest::query()->where('bid_id', $bid->id)->value('lines') ?? [])->keyBy('product_id');

                return [
                    'ordered_at' => today()->toDateString(),
                    'lines' => $bid->lines->map(fn (BidLine $l) => [
                        'id' => $l->id,
                        'article' => $l->product?->name ?? $l->mpn,
                        'quantity_ordered' => $l->quantity_ordered ?? max($l->min_quantity, (int) ($requested[$l->product_id]['quantity'] ?? 0)),
                    ])->all(),
                ];
            })
            ->schema([
                DatePicker::make('ordered_at')->label('Besteld op')->native(false)->displayFormat('d-m-Y')->required(),
                Repeater::make('lines')
                    ->label('Artikelen')
                    ->addable(false)->deletable(false)->reorderable(false)
                    ->columns(3)
                    ->schema([
                        TextInput::make('article')->label('Artikel')->disabled()->dehydrated(false)->columnSpan(2),
                        TextInput::make('quantity_ordered')->label('Aantal')->numeric()->minValue(0)->required(),
                        Hidden::make('id'),
                    ]),
            ])
            ->action(function (Model $record, array $data) {
                $bid = self::bid($record);

                foreach ($data['lines'] as $line) {
                    BidLine::query()->where('bid_id', $bid->id)->whereKey($line['id'])
                        ->update(['quantity_ordered' => (int) $line['quantity_ordered'], 'ordered_at' => $data['ordered_at']]);
                }

                $bid->update(['status' => 'ordered']);

                Task::query()->where('subject_type', $bid->getMorphClass())->where('subject_id', $bid->id)
                    ->whereIn('status', TaskStatus::active())->get()
                    ->each(fn (Task $t) => $t->resolve(TaskStatus::Done, 'Besteld op '.date('d-m-Y', strtotime($data['ordered_at']))));
            })
            ->successNotificationTitle('Bestelling vastgelegd');
    }
}
