<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Models\ReceiptSocial;
use App\Models\Season;
use App\Models\Zone;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

trait FiltersReceiptSocialIndex
{
    /**
     * Build the filtered receipt-social query used by index / statistics / exports.
     *
     * @return array{0: Builder, 1: array<string, mixed>}
     */
    protected function buildReceiptSocialIndexQuery(Request $request, bool $withListingRelations = true): array
    {
        $filters = [
            'phone' => null,
            'client_name' => null,
            'order_num' => null,
            'client_type' => null,
            'delivery_status' => null,
            'payment_status' => null,
            'staff_id' => null,
            'delivery_man_id' => null,
            'from' => null,
            'to' => null,
            'from_date' => null,
            'to_date' => null,
            'date_type' => null,
            'social_id' => null,
            'exclude' => null,
            'include' => null,
            'sent_to_delivery' => null,
            'confirm' => null,
            'quickly' => null,
            'done' => null,
            'supplied' => null,
            'returned' => null,
            'country_id' => null,
            'playlist_status' => null,
            'description' => null,
            'deleted' => null,
            'deposit_type' => null,
            'total_cost' => null,
            'financial_account_id' => null,
            'website_setting_id' => null,
            'product_type' => null,
            'isShopify' => null,
            'isHold' => null,
            'general_search' => null,
            'selectedProducts' => null,
            'zone_id' => null,
            'has_followup' => null,
            'shopify_order_num' => null,
            'tracking_number' => null,
            'status_code' => null,
            'quickly_return' => null,
            'utm' => null,
            'season_ids' => null,
        ];

        if ($request->filled('deleted')) {
            abort_if(Gate::denies('soft_delete'), Response::HTTP_FORBIDDEN, '403 Forbidden');
            $filters['deleted'] = 1;
            $receipts = ReceiptSocial::onlyTrashed();
        } else {
            $receipts = ReceiptSocial::query();
        }

        if ($withListingRelations) {
            $receipts = $receipts
                ->with([
                    'staff:id,name',
                    'delivery_man:id,name',
                    'socials:id,name',
                    'shipping_country:id,name',
                    'financial_account:id,account',
                ])
                ->withCount(['receiptsReceiptSocialProducts', 'followups']);
        }

        if ($request->general_search != null) {
            $filters['general_search'] = $request->general_search;
            $general_search = $request->general_search;
            $receipts = $receipts->where(function ($query) use ($general_search) {
                $query->where('order_num', 'like', '%' . $general_search . '%')
                    ->orWhere('phone_number', 'like', '%' . $general_search . '%')
                    ->orWhere('phone_number_2', 'like', '%' . $general_search . '%')
                    ->orWhere('client_name', 'like', '%' . $general_search . '%')
                    ->orWhere('shopify_order_num', 'like', '%' . $general_search . '%')
                    ->orWhere('tracking_number', 'like', '%' . $general_search . '%');
            });
        }

        if ($request->shopify_order_num != null) {
            $filters['shopify_order_num'] = $request->shopify_order_num;
            $receipts = $receipts->where('shopify_order_num', 'like', '%' . $request->shopify_order_num . '%');
        }

        if ($request->tracking_number != null) {
            $filters['tracking_number'] = $request->tracking_number;
            $receipts = $receipts->where('tracking_number', 'like', '%' . $request->tracking_number . '%');
        }

        if ($request->selectedProducts != null) {
            $filters['selectedProducts'] = $request->selectedProducts;
            $selectedProducts = $request->selectedProducts;
            $receipts = $receipts->whereHas('receiptsReceiptSocialProducts', function ($query) use ($selectedProducts) {
                $query->whereIn('receipt_social_product_id', $selectedProducts);
            });
        }

        if ($request->client_type != null) {
            $filters['client_type'] = $request->client_type;
            $receipts = $receipts->where('client_type', $request->client_type);
        }

        if ($request->has_followup != null) {
            $filters['has_followup'] = $request->has_followup;
            if ($request->has_followup == 1) {
                $receipts = $receipts->whereHas('followups');
            } else {
                $receipts = $receipts->whereDoesntHave('followups');
            }
        }

        if ($request->status_code != null) {
            $filters['status_code'] = $request->status_code;
            if ($request->status_code == 'other') {
                $receipts = $receipts->whereNotIn('status_code', ['OFD', 'POD', 'AH']);
            } else {
                $receipts = $receipts->where('status_code', $request->status_code);
            }
        }

        if ($request->utm != null) {
            $filters['utm'] = $request->utm;
            $receipts = $receipts->where('utm_details', 'like', '%' . $request->utm . '%');
        }

        if ($request->quickly_return != null) {
            $filters['quickly_return'] = $request->quickly_return;
            $receipts = $receipts->where('quickly_return', $request->quickly_return == 1 ? 1 : 0);
        }

        if ($request->country_id != null) {
            $filters['country_id'] = $request->country_id;
            $receipts = $receipts->where('shipping_country_id', $request->country_id);
        }

        if ($request->isHold != null) {
            $filters['isHold'] = $request->isHold;
            $receipts = $receipts->where('hold', $request->isHold);
        }

        if ($request->zone_id != null) {
            $filters['zone_id'] = $request->zone_id;
            $zone = Zone::with('countries')->find($request->zone_id);
            if ($zone) {
                $receipts = $receipts->whereIn('shipping_country_id', $zone->countries->pluck('id'));
            }
        }

        if ($request->isShopify != null) {
            $filters['isShopify'] = $request->isShopify;
            if ($request->isShopify == 1) {
                $receipts = $receipts->whereNotNull('shopify_id');
            } else {
                $receipts = $receipts->whereNull('shopify_id');
            }
        }

        if ($request->sent_to_delivery != null) {
            $filters['sent_to_delivery'] = $request->sent_to_delivery;
            if ($request->sent_to_delivery) {
                $receipts = $receipts->whereNotNull('send_to_delivery_date');
            } else {
                $receipts = $receipts->whereNull('send_to_delivery_date');
            }
        }

        if ($request->product_type != null) {
            $filters['product_type'] = $request->product_type;
            if ($request->product_type == 1) {
                $receipts = $receipts->whereHas('receiptsReceiptSocialProducts.products', function ($query) {
                    $query->where('product_type', 'season');
                });
            } else {
                $receipts = $receipts->whereHas('receiptsReceiptSocialProducts.products', function ($query) {
                    $query->where('product_type', '!=', 'season')->orWhereNull('product_type');
                });
            }
        }

        if ($request->social_id != null) {
            $filters['social_id'] = $request->social_id;
            $socialId = $request->social_id;
            $receipts = $receipts->whereHas('socials', function ($q) use ($socialId) {
                $q->where('id', $socialId);
            });
        }

        if ($request->deposit_type != null) {
            $filters['deposit_type'] = $request->deposit_type;
            $receipts = $receipts->where('deposit_type', $request->deposit_type);
        }

        if ($request->total_cost != null) {
            $filters['total_cost'] = $request->total_cost;
            $receipts = $receipts->where('total_cost', '>=', $request->total_cost);
        }

        if ($request->financial_account_id != null) {
            $filters['financial_account_id'] = $request->financial_account_id;
            $receipts = $receipts->where('financial_account_id', $request->financial_account_id);
        }

        if ($request->done != null) {
            $filters['done'] = $request->done;
            $receipts = $receipts->where('done', $request->done);
        }

        if ($request->supplied != null) {
            $filters['supplied'] = $request->supplied;
            $receipts = $receipts->where('supplied', $request->supplied);
        }

        if ($request->confirm != null) {
            $filters['confirm'] = $request->confirm;
            $receipts = $receipts->where('confirm', $request->confirm);
        }

        if ($request->returned != null) {
            $filters['returned'] = $request->returned;
            $receipts = $receipts->where('returned', $request->returned);
        }

        if ($request->playlist_status != null) {
            $filters['playlist_status'] = $request->playlist_status;
            $receipts = $receipts->where('playlist_status', $request->playlist_status);
        }

        if ($request->quickly != null) {
            $filters['quickly'] = $request->quickly;
            $receipts = $receipts->where('quickly', $request->quickly);
        }

        if ($request->staff_id != null) {
            $filters['staff_id'] = $request->staff_id;
            $receipts = $receipts->where('staff_id', $request->staff_id);
        }

        if ($request->website_setting_id != null) {
            $filters['website_setting_id'] = $request->website_setting_id;
            $receipts = $receipts->where('website_setting_id', $request->website_setting_id);
        }

        if ($request->delivery_man_id != null) {
            $filters['delivery_man_id'] = $request->delivery_man_id;
            $receipts = $receipts->where('delivery_man_id', $request->delivery_man_id);
        }

        if ($request->description != null) {
            $filters['description'] = $request->description;
            $description = $request->description;
            $receipts = $receipts->whereHas('receiptsReceiptSocialProducts', function ($query) use ($description) {
                $query->where('description', 'like', '%' . $description . '%');
            });
        }

        if ($request->phone != null) {
            $filters['phone'] = $request->phone;
            $phone = $request->phone;
            $receipts = $receipts->where(function ($query) use ($phone) {
                $query->where('phone_number', 'like', '%' . $phone . '%')
                    ->orWhere('phone_number_2', 'like', '%' . $phone . '%');
            });
        }

        if ($request->client_name != null) {
            $filters['client_name'] = $request->client_name;
            $receipts = $receipts->where('client_name', 'like', '%' . $request->client_name . '%');
        }

        if ($request->order_num != null) {
            $filters['order_num'] = $request->order_num;
            $receipts = $receipts->where('order_num', 'like', '%' . $request->order_num . '%');
        }

        if ($request->delivery_status != null) {
            $filters['delivery_status'] = $request->delivery_status;
            $receipts = $receipts->where('delivery_status', $request->delivery_status);
        }

        if ($request->payment_status != null) {
            $filters['payment_status'] = $request->payment_status;
            $receipts = $receipts->where('payment_status', $request->payment_status);
        }

        if ($request->from != null && $request->to != null) {
            $filters['from'] = $request->from;
            $filters['to'] = $request->to;
            $receipts = $receipts->whereBetween('order_num', ['receipt-social#' . $request->from, 'receipt-social#' . $request->to]);
        }

        if ($request->from_date != null && $request->to_date != null && $request->date_type != null) {
            $filters['from_date'] = \Carbon\Carbon::createFromFormat(config('panel.date_format') . ' ' . config('panel.time_format'), $request->from_date . ' ' . '12:00 am')->format('Y-m-d H:i:s');
            $filters['to_date'] = \Carbon\Carbon::createFromFormat(config('panel.date_format') . ' ' . config('panel.time_format'), $request->to_date . ' ' . '11:59 pm')->format('Y-m-d H:i:s');
            $filters['date_type'] = $request->date_type;
            $receipts = $receipts->whereBetween($request->date_type, [$filters['from_date'], $filters['to_date']]);
        }

        if ($request->season_ids != null) {
            $season_ids = array_filter((array) $request->season_ids);
            $filters['season_ids'] = !empty($season_ids) ? $season_ids : null;
            if (!empty($season_ids)) {
                $selectedSeasons = Season::whereIn('id', $season_ids)->get();
                $receipts = $receipts->where(function ($query) use ($selectedSeasons) {
                    foreach ($selectedSeasons as $season) {
                        $start = Carbon::parse($season->getRawStartDate())->startOfDay()->format('Y-m-d H:i:s');
                        $end = Carbon::parse($season->getRawEndDate())->endOfDay()->format('Y-m-d H:i:s');
                        $query->orWhereBetween('created_at', [$start, $end]);
                    }
                });
            }
        }

        if ($request->exclude != null) {
            $filters['exclude'] = $request->exclude;
            $exclude2 = [];
            foreach (explode(',', $request->exclude) as $exc) {
                $exclude2[] = $exc;
            }
            $receipts = $receipts->where(function ($query) use ($exclude2) {
                for ($i = 0; $i < count($exclude2); $i++) {
                    $query->orWhere('order_num', 'not like', '%' . $exclude2[$i] . '%');
                }
            });
        }

        if ($request->include != null) {
            $filters['include'] = $request->include;
            $include2 = [];
            foreach (explode(',', $request->include) as $inc) {
                foreach (explode(' ', $inc) as $inccc) {
                    $include2[] = $inccc;
                }
            }
            $receipts = $receipts->where(function ($query) use ($include2) {
                for ($i = 0; $i < count($include2); $i++) {
                    $query->orWhere('order_num', 'like', '%#' . $include2[$i]);
                }
            });
        }

        return [$receipts, $filters];
    }

    protected function calculateReceiptSocialStatistics(Builder $query): array
    {
        $statisticsQuery = clone $query;
        $statisticsQuery->getQuery()->columns = null;
        $statisticsQuery->getQuery()->orders = null;
        $statisticsQuery->getQuery()->groups = null;
        $statisticsQuery->getQuery()->havings = null;
        $statisticsQuery->setEagerLoads([]);

        $statisticsData = $statisticsQuery->selectRaw('
                COALESCE(SUM(commission), 0) as total_commission,
                COALESCE(SUM(extra_commission), 0) as total_extra_commission,
                COALESCE(SUM(shipping_country_cost), 0) as total_shipping_country_cost,
                COALESCE(SUM(deposit), 0) as total_deposit,
                COALESCE(SUM(total_cost), 0) as total_total_cost,
                COALESCE(SUM(discounted_amount), 0) as total_discounted_amount
            ')->first();

        return [
            'total_total_cost_without_deposit' => $statisticsData->total_total_cost + $statisticsData->total_extra_commission - $statisticsData->total_deposit - $statisticsData->total_discounted_amount,
            'total_shipping_country_cost' => $statisticsData->total_shipping_country_cost,
            'total_deposit' => $statisticsData->total_deposit,
            'total_total_cost' => $statisticsData->total_total_cost + $statisticsData->total_extra_commission - $statisticsData->total_discounted_amount,
            'total_grand_total' => $statisticsData->total_total_cost + $statisticsData->total_extra_commission - $statisticsData->total_discounted_amount + $statisticsData->total_shipping_country_cost - $statisticsData->total_deposit,
        ];
    }
}
