<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class SystemSetting extends Model
{
    protected $fillable = ['key', 'value', 'type', 'description'];

    public const DEFAULTS = [
        'currency_name' => ['value' => 'CheckersCoins', 'type' => 'string', 'description' => 'Nome da moeda virtual da plataforma'],
        'coins_per_euro' => ['value' => '10', 'type' => 'int', 'description' => 'Taxa de conversão (moedas por 1 EUR)'],
        'platform_fee_rate' => ['value' => '0.10', 'type' => 'float', 'description' => 'Taxa retida pela plataforma (ex: 0.10 = 10%)'],
        'default_competitive_entry_fee' => ['value' => '10', 'type' => 'float', 'description' => 'Taxa de entrada padrão em partidas competitivas'],
        'default_tournament_entry_fee' => ['value' => '20', 'type' => 'float', 'description' => 'Taxa de entrada padrão em torneios'],
        'maintenance_mode' => ['value' => '0', 'type' => 'bool', 'description' => 'Ativa/desativa modo de manutenção'],
    ];

    public static function getValue(string $key, mixed $default = null): mixed
    {
        if (!Schema::hasTable('system_settings')) {
            $fallback = self::DEFAULTS[$key] ?? null;
            return $fallback ? self::castValue($fallback['value'], $fallback['type']) : $default;
        }

        $setting = self::where('key', $key)->first();
        if (!$setting) {
            $fallback = self::DEFAULTS[$key] ?? null;
            return $fallback ? self::castValue($fallback['value'], $fallback['type']) : $default;
        }

        return self::castValue($setting->value, $setting->type);
    }

    public static function setValue(string $key, mixed $value, ?string $type = null, ?string $description = null): self
    {
        $meta = self::DEFAULTS[$key] ?? ['type' => 'string', 'description' => null];
        $resolvedType = $type ?? $meta['type'];
        $stored = $resolvedType === 'bool' ? ((bool) $value ? '1' : '0') : (string) $value;

        return self::updateOrCreate(
            ['key' => $key],
            [
                'value' => $stored,
                'type' => $resolvedType,
                'description' => $description ?? $meta['description'],
            ]
        );
    }

    public static function allAsMap(): array
    {
        $map = [];
        foreach (self::DEFAULTS as $key => $meta) {
            $map[$key] = self::castValue($meta['value'], $meta['type']);
        }

        if (Schema::hasTable('system_settings')) {
            foreach (self::all() as $setting) {
                $map[$setting->key] = self::castValue($setting->value, $setting->type);
            }
        }

        return $map;
    }

    private static function castValue(string $value, string $type): mixed
    {
        return match ($type) {
            'int', 'integer' => (int) $value,
            'float', 'double' => (float) $value,
            'bool', 'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            default => $value,
        };
    }
}
