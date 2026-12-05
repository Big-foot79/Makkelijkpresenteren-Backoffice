<?php

namespace App\Filament\Pages;

use App\Enrichment\AiClient;
use App\Models\Setting;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Backoffice settings for administrators: Icecat and the AI connection. */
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
        'ai.provider' => false,
        'ai.anthropic_key' => true,
        'ai.anthropic_model' => false,
        'ai.openai_key' => true,
        'ai.openai_model' => false,
        'ai.instructions' => false,
        'ai.use_examples' => false,
        'ai.banned_phrases' => false,
        'serpapi.key' => true,
        'mail.tenant_id' => false,
        'mail.client_id' => false,
        'mail.client_secret' => true,
        'mail.mailbox' => false,
        'bid.signature' => false,
        'quote.min_margin' => false,
        'odoo.url' => false,
        'odoo.database' => false,
        'odoo.company_id' => false,
        'odoo.api_key' => true,
        'odoo.key_expires_at' => false,
        'odoo.write' => false,
        'odoo.storable' => false,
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

        data_set($values, 'ai.use_examples', Setting::read('ai.use_examples', '1') === '1');
        data_set($values, 'odoo.write', Setting::read('odoo.write', '0') === '1');
        data_set($values, 'odoo.storable', Setting::read('odoo.storable', '1') === '1');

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
                Section::make('AI-teksten')
                    ->description('Voor de productomschrijving en SEO-teksten. Sleutels worden versleuteld opgeslagen en nooit getoond.')
                    ->columns(2)
                    ->schema([
                        Select::make('ai.provider')
                            ->label('Model')
                            ->options(AiClient::PROVIDERS)
                            ->placeholder('Uit')
                            ->live()
                            ->columnSpanFull(),
                        TextInput::make('ai.anthropic_key')
                            ->label('Anthropic API-sleutel')
                            ->password()->revealable()
                            ->placeholder(fn () => Setting::isSet('ai.anthropic_key') ? 'Ingesteld (leeg laten om te houden)' : null)
                            ->visible(fn ($get) => $get('ai.provider') === 'anthropic'),
                        TextInput::make('ai.anthropic_model')
                            ->label('Claude-model')
                            ->placeholder(AiClient::DEFAULT_MODELS['anthropic'])
                            ->visible(fn ($get) => $get('ai.provider') === 'anthropic'),
                        TextInput::make('ai.openai_key')
                            ->label('OpenAI API-sleutel')
                            ->password()->revealable()
                            ->placeholder(fn () => Setting::isSet('ai.openai_key') ? 'Ingesteld (leeg laten om te houden)' : null)
                            ->visible(fn ($get) => $get('ai.provider') === 'openai'),
                        TextInput::make('ai.openai_model')
                            ->label('OpenAI-model')
                            ->placeholder(AiClient::DEFAULT_MODELS['openai'])
                            ->visible(fn ($get) => $get('ai.provider') === 'openai'),
                        TextInput::make('serpapi.key')
                            ->label('SerpAPI-sleutel (Google-zoeken op fabrikantwebsites)')
                            ->password()->revealable()
                            ->placeholder(fn () => Setting::isSet('serpapi.key') ? 'Ingesteld (leeg laten om te houden)' : 'Optioneel')
                            ->helperText('Alleen voor merken met een fabrikantwebsite onder Merkafspraken. Gebruik een nieuwe sleutel: de oude stond in n8n en in een chat.')
                            ->columnSpanFull(),
                        Textarea::make('ai.instructions')
                            ->label('Extra instructies voor de teksten')
                            ->rows(4)
                            ->placeholder('Bijv.: spreek de lezer aan met "u"; noem bij displays altijd of ze geschikt zijn voor 24/7-gebruik.')
                            ->columnSpanFull(),
                        Textarea::make('ai.banned_phrases')
                            ->label('Woorden die als AI klinken')
                            ->rows(5)
                            ->helperText('Eén per regel. De AI mag ze niet gebruiken en de inhoudscontrole markeert ze ("Klinkt als AI").')
                            ->columnSpanFull(),
                        Toggle::make('ai.use_examples')
                            ->label('Eigen SEO als voorbeeld meegeven')
                            ->helperText('De AI krijgt tot 5 SEO-titels, metabeschrijvingen en focus keyphrases die jullie zelf schreven, eerst van hetzelfde merk of dezelfde categorie.')
                            ->columnSpanFull(),
                    ]),
                Section::make('Marge')
                    ->collapsible()
                    ->schema([
                        TextInput::make('quote.min_margin')->label('Minimummarge')->numeric()->suffix('%')->minValue(0)->maxValue(80)
                            ->helperText('Webshop: elke nacht en na het inlezen van een prijslijst komt elk product onder deze marge in de taak "Prijsafwijking" en onder Producten → "Marge te laag". Gerekend met de afgesproken inkoop (bid, prijslijst, adviesprijs min merkkorting), niet met distributeursprijzen. Offertes: een regel met minder marge kleurt rood. Het blokkeert niets.'),
                    ]),
                Section::make('Mailbox (Microsoft 365)')
                    ->description('Een gedeelde mailbox waarin bids, quotes en assortimentslijsten binnenkomen. Alleen lezen. Instellen: zie docs/BIDS.md (app-registratie, in Exchange alleen leesrecht op deze ene mailbox). Testen en ophalen onder Werk → Postvak.')
                    ->columns(2)
                    ->collapsible()
                    ->schema([
                        TextInput::make('mail.mailbox')->label('Mailbox')->email()->placeholder('bids@pro-vision.nl'),
                        TextInput::make('mail.tenant_id')->label('Directory-id (tenant)')->placeholder('xxxxxxxx-xxxx-…'),
                        TextInput::make('mail.client_id')->label('Toepassings-id (client)')->placeholder('xxxxxxxx-xxxx-…'),
                        TextInput::make('mail.client_secret')->label('Clientgeheim')->password()->revealable()
                            ->placeholder(fn () => Setting::isSet('mail.client_secret') ? 'Ingesteld (leeg laten om te houden)' : 'De waarde, niet het geheim-id'),
                        Textarea::make('bid.signature')->label('Ondertekening bidaanvragen')->rows(4)->columnSpanFull()
                            ->placeholder("Met vriendelijke groet,\n\nmakkelijkpresenteren.nl\nPro-Vision AV"),
                    ]),
                Section::make('Odoo')
                    ->description('Fase 7: de backoffice leest de Odoo-producten en koppelt ze op barcode. Er wordt nog niets naar Odoo geschreven. Maak in Odoo een aparte gebruiker met alleen leesrecht op Verkoop/Voorraad, en daar een API-sleutel (Mijn profiel → Accountbeveiliging → API-sleutel). Zie docs/ODOO.md.')
                    ->columns(2)
                    ->collapsible()
                    ->schema([
                        TextInput::make('odoo.url')->label('Adres')->url()->placeholder('https://odoo.pro-vision.nl'),
                        TextInput::make('odoo.database')->label('Database')->placeholder('Alleen nodig bij meerdere databases'),
                        TextInput::make('odoo.api_key')->label('API-sleutel')->password()->revealable()
                            ->placeholder(fn () => Setting::isSet('odoo.api_key') ? 'Ingesteld (leeg laten om te houden)' : 'Wordt versleuteld opgeslagen'),
                        DatePicker::make('odoo.key_expires_at')->label('Sleutel geldig tot')->native(false)->displayFormat('d-m-Y')
                            ->helperText('Odoo-sleutels gelden hooguit 3 maanden. Twee weken ervoor komt er een taak om een nieuwe te maken.'),
                        TextInput::make('odoo.company_id')->label('Bedrijfs-id in Odoo')->numeric()->placeholder('1')
                            ->helperText('Alleen producten van dit bedrijf (Pro-Vision AV BV = 1) en producten zonder bedrijf. Mart-Design blijft erbuiten.'),
                        Toggle::make('odoo.write')->label('Schrijven naar Odoo')
                            ->helperText('Uit: "Naar Odoo" doet alleen een proefrun en laat zien wat er zou gebeuren. Aan: producten en prijzen worden echt in Odoo gezet, altijd na jouw klik. De Odoo-gebruiker heeft dan schrijfrecht op producten nodig.'),
                        Toggle::make('odoo.storable')->label('Nieuwe producten: voorraad bijhouden')
                            ->helperText('Zet "Voorraad bijhouden" aan bij nieuwe producten in Odoo (zoals bij de Sony BZ35L).'),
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

            Setting::write($key, is_bool($value) ? ($value ? '1' : '0') : $value, $secret);
        }

        Notification::make()->title('Instellingen opgeslagen')->success()->send();
    }
}
