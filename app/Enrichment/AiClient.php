<?php

namespace App\Enrichment;

use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * One call to the chosen AI model (Systeem -> Instellingen): Claude (Anthropic) or OpenAI.
 * Returns the model's answer as a decoded JSON object.
 */
class AiClient
{
    public const PROVIDERS = [
        'anthropic' => 'Claude (Anthropic)',
        'openai' => 'OpenAI',
    ];

    public const DEFAULT_MODELS = [
        'anthropic' => 'claude-sonnet-5-5',
        'openai' => 'gpt-5.1',
    ];

    public static function configured(): bool
    {
        $provider = Setting::read('ai.provider');

        return $provider !== null && Setting::isSet("ai.{$provider}_key");
    }

    public static function provider(): ?string
    {
        return Setting::read('ai.provider');
    }

    public static function model(): string
    {
        $provider = self::provider() ?? 'anthropic';

        return Setting::read("ai.{$provider}_model") ?: self::DEFAULT_MODELS[$provider];
    }

    /** @return array<string, mixed> */
    public function json(string $system, string $user, int $maxTokens = 4000): array
    {
        $provider = self::provider();
        $key = $provider ? Setting::read("ai.{$provider}_key") : null;

        if (! $provider || ! $key) {
            throw new RuntimeException('Er is nog geen AI-koppeling ingesteld (Systeem → Instellingen).');
        }

        $text = match ($provider) {
            'anthropic' => $this->anthropic($key, $system, $user, $maxTokens),
            'openai' => $this->openai($key, $system, $user, $maxTokens),
            default => throw new RuntimeException("Onbekende AI-aanbieder: {$provider}"),
        };

        // Models sometimes wrap JSON in a code block; take the outermost object.
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        $decoded = $start !== false && $end !== false ? json_decode(substr($text, $start, $end - $start + 1), true) : null;

        if (! is_array($decoded)) {
            throw new RuntimeException('Het AI-antwoord was geen geldige JSON: '.str($text)->limit(200));
        }

        return $decoded;
    }

    private function anthropic(string $key, string $system, string $user, int $maxTokens): string
    {
        $response = Http::timeout(120)
            ->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])
            ->acceptJson()
            ->post('https://api.anthropic.com/v1/messages', [
                'model' => self::model(),
                'max_tokens' => $maxTokens,
                'system' => $system,
                'messages' => [['role' => 'user', 'content' => $user]],
            ]);

        if ($response->failed()) {
            throw new RuntimeException('Claude gaf een fout ('.$response->status().'): '.($response->json('error.message') ?? str($response->body())->limit(200)));
        }

        return collect($response->json('content') ?? [])->where('type', 'text')->pluck('text')->implode("\n");
    }

    private function openai(string $key, string $system, string $user, int $maxTokens): string
    {
        $response = Http::timeout(120)
            ->withToken($key)
            ->acceptJson()
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => self::model(),
                'max_completion_tokens' => $maxTokens,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $user],
                ],
            ]);

        if ($response->failed()) {
            throw new RuntimeException('OpenAI gaf een fout ('.$response->status().'): '.($response->json('error.message') ?? str($response->body())->limit(200)));
        }

        return (string) $response->json('choices.0.message.content');
    }
}
