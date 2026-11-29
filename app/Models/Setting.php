<?php

namespace App\Models;

use App\Models\Concerns\RecordsChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * Settings changed on screen (Systeem -> Instellingen). Secret values (API keys) are encrypted and
 * never appear in the change history.
 */
class Setting extends Model
{
    use RecordsChanges;

    protected $guarded = [];

    protected array $changeHistoryAlsoHidden = ['value'];

    protected function casts(): array
    {
        return ['is_secret' => 'boolean'];
    }

    public static function read(string $key, mixed $default = null): mixed
    {
        $setting = static::query()->where('key', $key)->first();

        if (! $setting || $setting->value === null || $setting->value === '') {
            return $default;
        }

        return $setting->is_secret ? rescue(fn () => Crypt::decryptString($setting->value), $default, false) : $setting->value;
    }

    public static function write(string $key, mixed $value, bool $secret = false): void
    {
        $value = $value === null || $value === '' ? null : (string) $value;

        static::query()->updateOrCreate(['key' => $key], [
            'value' => $value !== null && $secret ? Crypt::encryptString($value) : $value,
            'is_secret' => $secret,
        ]);
    }

    public static function isSet(string $key): bool
    {
        return filled(static::read($key));
    }
}
