<?php

namespace App\Odoo;

use App\Models\Setting;
use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Odoo's External JSON-2 API (Odoo 19+): POST /json/2/<model>/<method> with an API key as bearer.
 * The older XML-RPC/JSON-RPC API is deprecated since Odoo 19. This client only reads for now;
 * writing comes later, behind its own switch.
 */
class OdooClient
{
    public function __construct(
        private readonly string $url,
        private readonly string $apiKey,
        private readonly ?string $database = null,
    ) {}

    public static function configured(): bool
    {
        return filled(Setting::read('odoo.url')) && Setting::isSet('odoo.api_key');
    }

    public static function make(): self
    {
        if (! self::configured()) {
            throw new RuntimeException('Odoo is nog niet ingesteld. Vul adres en API-sleutel in onder Systeem → Instellingen → Odoo.');
        }

        return new self(rtrim((string) Setting::read('odoo.url'), '/'), (string) Setting::read('odoo.api_key'), Setting::read('odoo.database') ?: null);
    }

    /**
     * Call a model method with named parameters, e.g. call('product.template', 'search_count', ['domain' => []]).
     * Always in Dutch: names in Odoo are stored per language, and without a language Odoo reads and writes
     * the English one, which the team never sees.
     */
    public function call(string $model, string $method, array $params = []): mixed
    {
        $params['context'] = array_merge(['lang' => self::lang()], $params['context'] ?? []);
        $response = $this->request()->post("{$this->url}/json/2/{$model}/{$method}", $params);

        if ($response->failed()) {
            $message = $response->json('message') ?: $response->reason();

            throw new RuntimeException(match ($response->status()) {
                401 => 'Odoo weigert de API-sleutel (verlopen of ingetrokken?). Maak een nieuwe aan en vul die in onder Systeem → Instellingen → Odoo.',
                403 => "Geen rechten in Odoo voor {$model}.{$method}: {$message}",
                404 => "Odoo kent {$model}.{$method} niet, of het adres klopt niet (JSON-2 API vanaf Odoo 19).",
                default => "Odoo gaf fout {$response->status()} bij {$model}.{$method}: {$message}",
            });
        }

        return $response->json();
    }

    /** @return list<array> */
    public function searchRead(string $model, array $domain, array $fields, int $limit = 0, int $offset = 0, ?string $order = null): array
    {
        return $this->call($model, 'search_read', array_filter([
            'domain' => $domain,
            'fields' => $fields,
            'limit' => $limit ?: null,
            'offset' => $offset ?: null,
            'order' => $order,
            'context' => ['active_test' => true],
        ], fn ($v) => $v !== null)) ?? [];
    }

    /**
     * All matching records, page by page.
     *
     * @return Generator<int, array>
     */
    public function all(string $model, array $domain, array $fields, int $pageSize = 500): Generator
    {
        $offset = 0;

        do {
            $rows = $this->searchRead($model, $domain, $fields, $pageSize, $offset, 'id');

            foreach ($rows as $row) {
                yield $row;
            }

            $offset += $pageSize;
        } while (count($rows) === $pageSize);
    }

    public static function lang(): string
    {
        return (string) (Setting::read('odoo.lang') ?: 'nl_NL');
    }

    /** Whether writing to Odoo is switched on (Systeem → Instellingen → Odoo). Off = only trial runs. */
    public static function canWrite(): bool
    {
        return Setting::read('odoo.write', '0') === '1';
    }

    /** Create one record; returns its id. */
    public function create(string $model, array $values): int
    {
        $this->guardWrite();
        $ids = $this->call($model, 'create', ['vals_list' => [$values]]);

        return (int) (is_array($ids) ? $ids[0] : $ids);
    }

    public function write(string $model, array $ids, array $values, array $context = []): void
    {
        $this->guardWrite();
        $this->call($model, 'write', array_filter(['ids' => $ids, 'vals' => $values, 'context' => $context]));
    }

    /** @return list<int> */
    public function search(string $model, array $domain, int $limit = 0): array
    {
        return $this->call($model, 'search', array_filter(['domain' => $domain, 'limit' => $limit ?: null], fn ($v) => $v !== null)) ?? [];
    }

    private function guardWrite(): void
    {
        if (! self::canWrite()) {
            throw new RuntimeException('Schrijven naar Odoo staat uit (Systeem → Instellingen → Odoo).');
        }
    }

    /** Number of saleable product templates the key can see. */
    public function check(): int
    {
        return (int) $this->call('product.template', 'search_count', ['domain' => [['sale_ok', '=', true]]]);
    }

    private function request(): PendingRequest
    {
        return Http::withToken($this->apiKey, 'bearer')
            ->withHeaders(array_filter([
                'X-Odoo-Database' => $this->database,
                'User-Agent' => 'makkelijkpresenteren-backoffice',
            ]))
            ->acceptJson()
            ->asJson()
            ->timeout(60)
            ->retry(2, 1000, throw: false);
    }
}
