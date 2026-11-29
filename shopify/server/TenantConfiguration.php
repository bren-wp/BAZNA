<?php
declare(strict_types=1);
namespace Brendigo\Bazna\Shopify;
use RuntimeException;

final class TenantConfiguration
{
    private static function stores(string $allowed): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', strtolower($allowed))))));
    }

    public static function load(string $directory, string $shop, string $allowed): array
    {
        $shop = ProxySignature::shop($shop);
        ProxySignature::requireInstalled($shop, $allowed);
        $keys = ['BAZNA_TRADER_OIB', 'BAZNA_TRADER_MB', 'BAZNA_MAIN_STORE_TYPE',
            'BAZNA_MAIN_STORE_ADDRESS', 'BAZNA_MAIN_STORE_CODE'];
        $file = rtrim($directory, '/') . '/tenant-config.json';
        if (is_link($file)) throw new RuntimeException('Neispravna konfiguracija trgovine.');
        if (!is_file($file)) {
            if (count(self::stores($allowed)) !== 1) return [];
            $legacy = [];
            foreach ($keys as $key) $legacy[$key] = (string) (getenv($key) ?: '');
            return $legacy;
        }
        if (filesize($file) > 16384) throw new RuntimeException('Prevelika konfiguracija trgovine.');
        $data = json_decode((string) file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['shop'] ?? null) !== $shop ||
            array_diff(array_keys($data), array_merge(['shop'], $keys)) !== []) {
            throw new RuntimeException('Konfiguracija ne odgovara Shopify trgovini.');
        }
        $result = [];
        foreach ($keys as $key) {
            $value = $data[$key] ?? '';
            if (!is_string($value) || strlen($value) > 400 || preg_match('/[\\x00-\\x1f]/', $value)) {
                throw new RuntimeException('Nevaljana postavka Shopify trgovine.');
            }
            $result[$key] = $value;
        }
        return $result;
    }

    public static function token(string $shop, string $allowed, string $boundShop, string $token): string
    {
        $shop = ProxySignature::shop($shop);
        ProxySignature::requireInstalled($shop, $allowed);
        if (($boundShop === '' && count(self::stores($allowed)) !== 1) ||
            ($boundShop !== '' && ProxySignature::shop($boundShop) !== $shop) ||
            strlen($token) < 20 || strlen($token) > 2048 || preg_match('/[\\x00-\\x20]/', $token)) {
            throw new RuntimeException('Pristupni token nije vezan uz odabranu trgovinu.');
        }
        return $token;
    }
}
