<?php

namespace App\Support;

use App\Models\Country;
use App\Models\FinancialAccount;
use App\Models\ReceiptSocialProduct;
use App\Models\Season;
use App\Models\Social;
use App\Models\User;
use App\Models\WebsiteSetting;
use App\Models\Zone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class ReceiptSocialIndexCache
{
    public const STAFFS = 'receipt_social_index_staffs_v2';
    public const DELIVERY_MANS = 'receipt_social_index_delivery_mans_v2';
    public const SOCIALS = 'receipt_social_index_socials_v2';
    public const SEASONS = 'receipt_social_index_seasons_v2';
    public const COUNTRIES = 'receipt_social_index_countries_v2';
    public const WEBSITES = 'receipt_social_index_websites_v2';
    public const FINANCIAL_ACCOUNTS = 'receipt_social_index_financial_accounts_v2';
    public const PRODUCTS = 'receipt_social_index_products_v2';
    public const ZONES = 'receipt_social_index_zones_v2';

    public static function forgetFor(Model $model): void
    {
        foreach (self::keysFor($model) as $key) {
            Cache::forget($key);
        }
    }

    public static function forgetAll(): void
    {
        foreach (self::allKeys() as $key) {
            Cache::forget($key);
        }
    }

    /**
     * @return array<int, string>
     */
    public static function keysFor(Model $model): array
    {
        return match (true) {
            $model instanceof User => [self::STAFFS, self::DELIVERY_MANS],
            $model instanceof Social => [self::SOCIALS],
            $model instanceof Season => [self::SEASONS],
            $model instanceof Country => [self::COUNTRIES],
            $model instanceof WebsiteSetting => [self::WEBSITES],
            $model instanceof FinancialAccount => [self::FINANCIAL_ACCOUNTS],
            $model instanceof ReceiptSocialProduct => [self::PRODUCTS],
            $model instanceof Zone => [self::ZONES],
            default => [],
        };
    }

    /**
     * @return array<int, string>
     */
    public static function allKeys(): array
    {
        return [
            self::STAFFS,
            self::DELIVERY_MANS,
            self::SOCIALS,
            self::SEASONS,
            self::COUNTRIES,
            self::WEBSITES,
            self::FINANCIAL_ACCOUNTS,
            self::PRODUCTS,
            self::ZONES,
        ];
    }
}
