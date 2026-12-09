<?php

namespace App\Jobs;

use App\Models\AdsAccount;
use App\Models\Country;
use App\Models\ReceiptSocial;
use App\Models\ReceiptSocialProduct;
use App\Models\ReceiptSocialProductPivot;
use App\Models\WebsiteSetting;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Modules\Inventory\Services\InventoryLedger;

class ProcessShopifyOrderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     */
    public function __construct(
        private array $orderData,
        private WebsiteSetting $siteSettings
    ) {}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $logger = Log::build([
            'driver' => 'daily',
            'path' => storage_path('logs/shopify.log'),
            'level' => 'debug',
        ]);

        try {
            $shopify_id = $this->orderData['admin_graphql_api_id'];
            $shopify_order_num = $this->orderData['order_number'];
            $products = $this->orderData['line_items'];
            $shipping_address = $this->orderData['shipping_address'];
            $shipping_cost = $this->orderData['current_shipping_price_set']['shop_money']['amount'] ?? 0;
            $total = $this->orderData['current_total_price'];
            $discount = $this->orderData['current_total_discounts'] ?? 0;

            $customer_name = $shipping_address['name'];
            $customer_phone = preg_replace('/^20/', '0', str_replace('+', '', str_replace(' ', '', $shipping_address['phone'])));
            $customer_address = $shipping_address['address1'] . ', ' . $shipping_address['address2'] . ', ' . $shipping_address['city'] . ', ' . $shipping_address['province'] . ', ' . $shipping_address['country'] . ', ' . $shipping_address['zip'];

            $receiptSocial = ReceiptSocial::where('shopify_id', $shopify_id)->where('website_setting_id', $this->siteSettings->id)->first();
            $country = Country::where('shopify_name', $shipping_address['province'])->first();
            $is_new_order = false;
            if (!$receiptSocial) {
                $receiptSocial = new ReceiptSocial();
                $receiptSocial->shopify_id = $shopify_id;
                $receiptSocial->shopify_order_num = $shopify_order_num;
                $receiptSocial->website_setting_id = $this->siteSettings->id;
                $is_new_order = true;
            }
            if (
                isset($this->orderData['landing_site'])
                && $this->orderData['landing_site'] != ''
                && $this->orderData['landing_site'] != '/en'
                && $this->orderData['landing_site'] != '/ar'
                && $this->orderData['landing_site'] != '/'
            ) {
                $receiptSocial->utm_details = $this->orderData['landing_site'] ?? '';
            }
            if ($receiptSocial->utm_details) {
                $adHistory = getAdHistoryByUtm('shopify', $receiptSocial->utm_details, date('Y-m-d'));
            } else {
                $adAccount = AdsAccount::find(1);
                $adHistory = getAdHistoryForOrganicOrders($adAccount, 'shopify', date('Y-m-d'));
            }
            $receiptSocial->ad_history_id = $adHistory->id ?? null;
            $receiptSocial->client_name = $customer_name;
            $receiptSocial->client_type = 'individual';
            $receiptSocial->phone_number = $customer_phone;
            $receiptSocial->discount = $discount;
            $receiptSocial->discounted_amount = $discount;
            $receiptSocial->discount_type = 'fixed';
            $receiptSocial->total_cost = $total - $shipping_cost + $discount;
            $receiptSocial->shipping_country_id = $country ? $country->id : null;
            $receiptSocial->shipping_country_cost = $shipping_cost;
            $receiptSocial->shipping_address = $customer_address;
            $receiptSocial->save();

            if ($receiptSocial->ad_history_id) {
                RecalculateAdsAccountHistory::dispatch($receiptSocial->ad_history_id);
            }

            $updatedOrCreatedProducts = [];
            foreach ($products as $product) {
                if ($product['current_quantity'] > 0) {
                    $receiptSocialProduct = ReceiptSocialProduct::updateOrCreate(
                        [
                            'website_setting_id' => $this->siteSettings->id,
                            'name' => $product['name'],
                            'shopify_id' => $product['product_id'],
                        ],
                        [
                            'shopify_product_id' => (string)$product['product_id'],
                            'shopify_variant_id' => (string)$product['variant_id'],
                            'price' => $product['price'],
                        ]
                    );

                    if ($this->siteSettings->shopify_access_token && $receiptSocialProduct->wasRecentlyCreated) {
                        VairantShopifyMediaJob::dispatch($receiptSocialProduct, $this->siteSettings);
                    }

                    $updatedOrCreatedProducts[] = $product['admin_graphql_api_id'];

                    $receiptSocialProductPivot = ReceiptSocialProductPivot::updateOrCreate(
                        [
                            'receipt_social_id' => $receiptSocial->id,
                            'shopify_id' => $product['admin_graphql_api_id'],
                        ],
                        [
                            'receipt_social_product_id' => $receiptSocialProduct->id,
                            'title' => $product['name'],
                            'quantity' => $product['quantity'],
                            'price' => $product['price'],
                            'total_cost' => $product['price'] * $product['quantity'],
                        ]
                    );
                    $propertiesString = '';

                    if ($is_new_order || $receiptSocialProductPivot->photos == null) {
                        $itemProperties = $product['properties'];
                        $propertiesArray = [];
                        $photos = [];
                        if (!empty($itemProperties)) {
                            $photos[0]['photo'] = null;
                            $photos[0]['note'] = null;
                            foreach ($itemProperties as $property) {
                                if (filter_var($property['value'], FILTER_VALIDATE_URL)) {
                                    $photos[0]['photo'] = $property['value'];
                                } else {
                                    $propertiesArray[] = $property['name'] . ': ' . $property['value'];
                                }
                            }
                            $propertiesString = implode(' | ', $propertiesArray);
                        }
                        $receiptSocialProductPivot->photos = $photos && count($photos) > 0 ? json_encode($photos, JSON_UNESCAPED_SLASHES) : null;
                        $receiptSocialProductPivot->description = $propertiesString;
                        $receiptSocialProductPivot->save();
                    }

                    app(InventoryLedger::class)->syncPivot($receiptSocialProductPivot->fresh(['boxDetails', 'receipt']), [
                        'allow_negative' => true,
                        'allow_unmapped' => true,
                        'quantity' => (int) $product['current_quantity'],
                        'shopify_variant_id' => (string) $product['variant_id'],
                        'website_setting_id' => $this->siteSettings->id,
                    ]);
                }
            }

            // Delete Products that are not in the request
            $removedProducts = ReceiptSocialProductPivot::where('receipt_social_id', $receiptSocial->id)
                ->whereNotNull('shopify_id');
            if ($updatedOrCreatedProducts !== []) {
                $removedProducts->whereNotIn('shopify_id', $updatedOrCreatedProducts);
            }
            $receiptSocialProducts = $removedProducts->get();

            foreach ($receiptSocialProducts as $receiptSocialProduct) {
                app(InventoryLedger::class)->releasePivot($receiptSocialProduct, [
                    'allow_negative' => true,
                    'allow_unmapped' => true,
                    'website_setting_id' => $this->siteSettings->id,
                ]);
                $receiptSocialProduct->delete();
            }

            $logger->debug('shopify:', ['success' => 'Success Shopify WebHook Order ' . ($is_new_order ? 'Created' : 'Updated') . ' ' . $shopify_order_num]);
        } catch (\Exception $e) {
            $logger->debug('shopify:', ['error' => 'Error Dispatch Shopify Order: ' . $e->getMessage()]);
            throw $e;
        }
    }
}
