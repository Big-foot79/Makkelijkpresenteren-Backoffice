<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Backoffice settings for administrators: Icecat now, the AI connection in phase 4c. */
class Settings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'Systeem';

    protected static ?int $navigationSort = 90;

    protected static ?string $title = 'Instellingen';

    /** Setting key => is secret. */
    public const KEYS = [
        'icecat.username' => false,
        'icecat.language' => false,
        'icecat.app_key' => true,
    ];

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public function mount(): void
    {
        $values = [];

        foreach (static::KEYS as $key => $secret) {
            // Secrets are never sent to the browser; an empty field keeps the stored value.
            data_set($values, $key, $secret ? null : Setting::read($key));
        }

        $this->form->fill($values);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Icecat')
                    ->description('Productinformatie per EAN via Open Icecat (gratis account). Alleen merken die zelf aan Icecat leveren.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('icecat.username')->label('Gebruikersnaam (shopname)')->required(),
                        Select::make('icecat.language')->label('Taal')->options(['NL' => 'Nederlands', 'EN' => 'Engels'])->required(),
                        TextInput::make('icecat.app_key')
                            ->label('App key (alleen Full Icecat)')
                            ->password()
                            ->revealable()
                            ->placeholder(fn () => Setting::isSet('icecat.app_key') ? 'Ingesteld (leeg laten om te houden)' : 'Niet nodig voor Open Icecat')
                            ->helperText('Met een betaald Full Icecat-account: te vinden op "Mijn Profiel" bij Icecat. Versleuteld opgeslagen.')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label('Opslaan')->submit('save')])]),
        ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();

        foreach (static::KEYS as $key => $secret) {
            $value = data_get($state, $key);

            if ($secret && blank($value)) {
                continue; // keep the stored secret
            }

            Setting::write($key, $value, $secret);
        }

        Notification::make()->title('Instellingen opgeslagen')->success()->send();
    }
}
