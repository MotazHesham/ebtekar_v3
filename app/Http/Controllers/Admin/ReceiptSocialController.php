<?php

namespace App\Http\Controllers\Admin;

use App\Exports\ReceiptSocialDeliveryExport;
use App\Exports\ReceiptSocialExport;
use App\Exports\ReceiptSocialResultsExport;
use App\Exports\CustomerReportExport;
use App\Http\Controllers\Controller;
use App\Http\Controllers\WaslaController;
use App\Http\Requests\MassDestroyReceiptSocialRequest;
use App\Http\Requests\StoreReceiptSocialRequest;
use App\Http\Requests\UpdateReceiptSocialRequest;
use App\Imports\ReceiptSocialImport;
use App\Jobs\RecalculateAdsAccountHistory;
use App\Models\AdsAccount;
use App\Models\AdsAccountDetail;
use App\Models\AdsAccountHistory;
use App\Models\Country;
use App\Models\EgyptExpressAirwayBill;
use App\Models\EmployeeShift;
use App\Models\ExcelFile;
use App\Models\FinancialAccount;
use App\Models\GeneralSetting;
use App\Models\ReceiptSocial;
use App\Models\ReceiptSocialProduct;
use App\Models\ReceiptSocialProductPivot;
use App\Models\ReceiptSocialBoxDetail;
use App\Models\Social;
use App\Services\EgyptExpressService;
use App\Support\OneTimePrint;
use App\Models\Season;
use App\Models\User;
use App\Models\WebsiteSetting;
use App\Models\Zone;
use Carbon\Carbon;
use Modules\Inventory\Exceptions\InventoryException;
use Modules\Inventory\Services\InventoryLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\ShiftService;
use App\Http\Controllers\Admin\Concerns\FiltersReceiptSocialIndex;
use App\Support\ReceiptSocialIndexCache;

class ReceiptSocialController extends Controller
{
    use FiltersReceiptSocialIndex;

    protected $shiftService;

    public function __construct(ShiftService $shiftService)
    {
        $this->shiftService = $shiftService;
    }

    public function upload_fedex(Request $request)
    {

        $now_time = time();
        $excelFile = new ExcelFile();
        $excelFile->type = 'social_delivery';

        $excelFile->addMedia(storage_path('tmp/uploads/' . basename($request->input('uploaded_file'))))->toMediaCollection('uploaded_file');

        $sheets = (new ReceiptSocialImport)->toCollection(storage_path('tmp/uploads/' . basename($request->input('uploaded_file'))));
        $accepted = [];
        $rejected = [];
        foreach ($sheets[0] as $key => $row) {
            if ($key != 0) {
                $receipt_social = ReceiptSocial::where('order_num', $row[1])->first();
                if ($receipt_social) {
                    $code_cost = $receipt_social->shipping_country->code_cost ?? 0;
                    if ($request->type == 'done') {
                        if ($receipt_social->done) {
                            $row[] = 'تم التسليم من قبل';
                            $rejected[] = $row;
                        } else {
                            $row[] = $code_cost;
                            $row[] = $row[3] - $code_cost;
                            $accepted[] = $row;
                            $receipt_social->done = 1;
                            $receipt_social->save();
                        }
                    } elseif ($request->type == 'supplied') {
                        if ($receipt_social->supplied) {
                            $row[] = 'تم التوريد من قبل';
                            $rejected[] = $row;
                        } else {
                            $row[] = $code_cost;
                            $row[] = $row[3] - $code_cost;
                            $accepted[] = $row;
                            $receipt_social->supplied = 1;
                            $receipt_social->save();
                            $receipt_social->add_income();
                        }
                    }
                } else {
                    $row[] = 'Not Found';
                    $rejected[] = $row;
                }
            }
        }
        $excelFile->results = json_encode([
            'accepted' => count($accepted),
            'rejected' => count($rejected),
        ]);

        $excelFile->type2 = $request->type;
        $rows = [
            'accepted' => $accepted,
            'rejected' => $rejected,
        ];
        $path = 'tmp/uploads/' . $now_time . '_social_receipts_results.xlsx';
        Excel::store(new ReceiptSocialResultsExport($rows), $path);
        $excelFile->addMedia(storage_path('app/' . $path))->toMediaCollection('result_file');
        $excelFile->save();
        return redirect()->route('admin.excel-files.index');
    }

    public function update_delivery_man(Request $request)
    {
        $receipt = ReceiptSocial::find($request->row_id);
        $receipt->delivery_man_id = $request->delivery_man_id;
        $receipt->send_to_delivery_date = date(config('panel.date_format') . ' ' . config('panel.time_format'));
        $receipt->delivery_status = 'on_delivery';
        $receipt->save();
        toast(__('flash.global.success_title'), 'success');
        return redirect()->route('admin.receipt-socials.index');
    }

    public function receive_money($id)
    {
        $receipt = ReceiptSocial::find($id);
        return view('partials.receive_money', compact('receipt'));
    }

    public function print(Request $request, $id)
    {
        if ($blocked = OneTimePrint::blocked($request, (int) $id, ReceiptSocial::class)) {
            return $blocked;
        }

        $receipts = ReceiptSocial::with('receiptsReceiptSocialProducts', 'staff', 'designer', 'manufacturer', 'preparer', 'shipmenter')->whereIn('id', [$id])->get();
        foreach ($receipts as $receipt) {
            $receipt->printing_times += 1;
            $receipt->save();
        }
        return OneTimePrint::response('admin.receiptSocials.print', compact('receipts'), $request);
    }

    public function update_statuses(Request $request)
    {
        $type = $request->type;
        $receipt = ReceiptSocial::findOrFail($request->id);



        if ($type == 'confirm') {
            $creatorShift = $this->shiftService->getOpenCreatorShift(auth()->user());

            if (! $creatorShift) {
                return [
                    'status' => '0',
                    'message' => 'You must have an open shift to confirm a receipt.',
                ];
            }

            if ($request->status == 1 && $receipt->creator_shift_id == null) {
                $receipt->creator_shift_id = $creatorShift->id;
            }
        }

        // Special handling for hold type when hold_in_playlist_status is set
        if ($request->type == 'hold' && $request->has('hold_in_playlist_status') && $request->hold_in_playlist_status && $request->status == 1) {
            // Hold on playlist status - don't set hold = 1 immediately
            // It will be set automatically when playlist status reaches hold_in_playlist_status
            $receipt->hold_in_playlist_status = $request->hold_in_playlist_status;
            $receipt->hold_reason = $request->hold_reason;
            $receipt->hold = 0; // Don't hold immediately
        } else {
            // Normal status update
            $receipt->$type = $request->status;

            if ($request->type == 'hold') {
                $receipt->hold_reason = $request->hold_reason;
                // Hold now or UnHold - clear hold_in_playlist_status
                $receipt->hold_in_playlist_status = null;
            }
        }

        $status = '1';
        if (in_array($request->type, ['done', 'returned']) && $request->status == 1) {
            $receipt->quickly = 0;
            $receipt->delivery_status = $type == 'done' ? 'delivered' : 'cancel';
            $receipt->payment_status = $type == 'done' ? 'paid' : 'unpaid';

            if ($type == 'done') {
                $receipt->done_time = date(config('panel.date_format') . ' ' . config('panel.time_format'));
            }
        }

        if (($type == 'supplied') && $request->status == 1) {
            $status = '2';
            $receipt->add_income();
        }

        try {
            DB::transaction(function () use ($receipt, $request, $type) {
                $receipt->save();

                if ($type === 'returned') {
                    $ledger = app(InventoryLedger::class);
                    if ((int) $request->status === 1) {
                        $ledger->reverseReceipt($receipt);
                    } else {
                        $ledger->reapplyReceipt($receipt);
                    }
                }
            });
        } catch (InventoryException $exception) {
            if ($request->ajax()) {
                return [
                    'status' => '0',
                    'message' => $exception->getMessage(),
                ];
            }

            alert($exception->getMessage(), '', 'error');

            return redirect()->back();
        }

        if (in_array($request->type, ['done', 'returned', 'confirm'])) {
            $adHistory = AdsAccountHistory::find($receipt->ad_history_id);
            if ($adHistory) {
                RecalculateAdsAccountHistory::dispatch($adHistory);
            }
        }

        if ($request->ajax()) {
            return [
                'status' => $status,
                'first' => '<i class="far fa-check-circle" style="padding: 5px; font-size: 20px; color: green;"></i>',
                'message' => '',
            ];
        } else {
            return redirect()->back();
        }
    }

    public function update_client_review_comment(Request $request)
    {
        $receipt = ReceiptSocial::findOrFail($request->id);
        $receipt->client_review_comment = $request->client_review_comment;
        $receipt->save();

        return response()->json([
            'success' => true,
            'message' => __('flash.global.update_title')
        ]);
    }

    public function duplicate($id)
    {

        $receipt_social = ReceiptSocial::findOrFail($id);

        $new_receipt = new ReceiptSocial;
        $new_receipt->client_name = $receipt_social->client_name;
        $new_receipt->phone_number = $receipt_social->phone_number;
        $new_receipt->phone_number_2 = $receipt_social->phone_number_2;
        $new_receipt->total_cost = $receipt_social->total_cost;
        $new_receipt->commission = $receipt_social->commission;
        $new_receipt->extra_commission = $receipt_social->extra_commission;
        $new_receipt->note = $receipt_social->note;
        $new_receipt->shipping_country_id = $receipt_social->shipping_country_id;
        $new_receipt->shipping_country_cost = $receipt_social->shipping_country_cost;
        $new_receipt->shipping_address = $receipt_social->shipping_address;
        $new_receipt->client_type = $receipt_social->client_type;
        $new_receipt->website_setting_id = $receipt_social->website_setting_id;
        $new_receipt->save();

        try {
            DB::transaction(function () use ($receipt_social, $new_receipt) {
                $receipt_products = ReceiptSocialProductPivot::with('boxDetails')->where('receipt_social_id', $receipt_social->id)->get();
                $ledger = app(InventoryLedger::class);

                foreach ($receipt_products as $row) {
                    $new_receipt_product = $row->replicate();
                    $new_receipt_product->receipt_social_id = $new_receipt->id;
                    $new_receipt_product->stock_applied_qty = 0;
                    $new_receipt_product->stock_baseline_qty = 0;
                    $new_receipt_product->save();

                    foreach ($row->boxDetails as $detail) {
                        $copy = $detail->replicate();
                        $copy->receipt_social_product_pivot_id = $new_receipt_product->id;
                        $copy->stock_applied_qty = 0;
                        $copy->stock_baseline_qty = 0;
                        $copy->save();
                    }

                    $ledger->syncPivot($new_receipt_product->fresh(['boxDetails', 'receipt']));
                }
            });
        } catch (InventoryException $exception) {
            $new_receipt->forceDelete();
            alert($exception->getMessage(), '', 'error');
            return redirect()->back();
        }

        alert('Receipt has been inserted successfully', '', 'success');
        return redirect()->back();
    }

    public function view_products(Request $request)
    {
        if ($request->ajax()) {
            $receipt = ReceiptSocial::withTrashed()->find($request->id);
            $products = ReceiptSocialProductPivot::where('receipt_social_id', $request->id)->latest()->get();
            return view('admin.receiptSocials.partials.view_products', compact('products', 'receipt'));
        } else {
            return '';
        }
    }

    public function destroy_product($id)
    {
        $receipt_social_product_pivot = ReceiptSocialProductPivot::find($id);
        $receipt = ReceiptSocial::find($receipt_social_product_pivot->receipt_social_id);
        if (!auth()->user()->is_admin) {
            if ($receipt->playlist_status != 'pending') {
                alert('لايمكن حذف منتج من هذه الفاتورة', '', 'error');
                return 1;
            }
        }

        try {
            DB::transaction(function () use ($receipt_social_product_pivot) {
                app(InventoryLedger::class)->releasePivot($receipt_social_product_pivot);
                $receipt_social_product_pivot->boxDetails()->delete();
                $receipt_social_product_pivot->delete();
            });
        } catch (InventoryException $exception) {
            alert($exception->getMessage(), '', 'error');
            return 1;
        }

        $receipt_social_products = ReceiptSocialProductPivot::where('receipt_social_id', $receipt->id)->get();
        $sum = 0;
        $sum2 = 0;
        $sum3 = 0;
        foreach ($receipt_social_products as $row) {
            $sum += $row->total_cost;
            $sum2 += $row->commission;
            $sum3 += ($row->extra_commission * $row->quantity);
        }
        $receipt->total_cost = $sum;
        $receipt->commission = $sum2;
        $receipt->extra_commission = $sum3;
        $receipt->save();


        // store the receipt social id in session so when redirect to the table open the popup to view products after delete
        session()->put('update_receipt_socail_id', $receipt->id);

        toast(__('flash.deleted'), 'success');
        return 1;
    }

    public function edit_product(Request $request)
    {
        if ($request->ajax()) {
            $receipt_social_product_pivot = ReceiptSocialProductPivot::with('boxDetails.product')->find($request->id);
            $receipt = ReceiptSocial::find($receipt_social_product_pivot->receipt_social_id);
            $products = ReceiptSocialProduct::where('website_setting_id', $receipt->website_setting_id)->latest()->get();
            return view('admin.receiptSocials.partials.edit_product', compact('receipt_social_product_pivot', 'products'));
        } else {

            $receipt_product_pivot = ReceiptSocialProductPivot::find($request->receipt_product_pivot_id);
            $receipt = ReceiptSocial::find($receipt_product_pivot->receipt_social_id);

            if (!auth()->user()->is_admin) {
                if ($receipt->playlist_status != 'pending') {
                    alert('لايمكن تعديل منتج في هذه الفاتورة', '', 'error');
                    return redirect()->back();
                }
            }

            DB::beginTransaction();
            try {
                $type = $request->type ?? $receipt_product_pivot->type ?? 'single';
                $receipt_product_pivot->type = $type;

                if ($type == 'single') {
                    $product = ReceiptSocialProduct::findOrFail($request->product_id);
                    $receipt_product_pivot->receipt_social_product_id = $request->product_id;
                    $receipt_product_pivot->title = $product->name;
                    $receipt_product_pivot->description = $request->description;
                    if (!auth()->user()->is_admin) {
                        $receipt_product_pivot->price = $product->price;
                        $receipt_product_pivot->total_cost = ($request->quantity * $product->price);
                    } else {
                        $receipt_product_pivot->price = $request->price;
                        $receipt_product_pivot->total_cost = ($request->quantity * $request->price);
                    }
                    $receipt_product_pivot->quantity = $request->quantity;
                    if ($request->extra_commission != null) {
                        $receipt_product_pivot->extra_commission = $request->extra_commission;
                    }
                    $receipt_product_pivot->commission = ($request->quantity *  $product->commission);
                    $product_for_season = $product;

                    app(InventoryLedger::class)->clearBoxDetails($receipt_product_pivot);
                } else {
                    // Box type - ONE pivot record, all products go to ReceiptSocialBoxDetail
                    // Box pivot does NOT reference a single product - it's a container
                    $receipt_product_pivot->receipt_social_product_id = null;
                    $receipt_product_pivot->title = $request->box_title ?? 'بوكس';
                    $receipt_product_pivot->description = $request->description;
                    $receipt_product_pivot->quantity = $request->quantity ?? 1;

                    // Calculate totals from box details ONLY
                    $total_box_cost = 0;
                    $total_box_quantity = 0;
                    $total_box_commission = 0;

                    if ($request->has('box_products') && is_array($request->box_products)) {
                        foreach ($request->box_products as $boxProduct) {
                            if (!empty($boxProduct['product_id']) && !empty($boxProduct['quantity'])) {
                                $boxProd = ReceiptSocialProduct::findOrFail($boxProduct['product_id']);
                                $boxQuantity = (int)$boxProduct['quantity'];
                                // Use box_price if provided, otherwise fall back to regular price
                                $boxPrice = $boxProduct['price'] ?? ($boxProd->box_price ?? $boxProd->price);
                                $boxTotal = $boxQuantity * $boxPrice;

                                $total_box_cost += $boxTotal;
                                $total_box_commission += ($boxQuantity * ($boxProd->commission ?? 0));
                                $total_box_quantity += $boxQuantity;
                                if (!isset($product_for_season)) {
                                    $product_for_season = $boxProd;
                                }
                            }
                        }
                    }

                    // Set pivot totals based on calculated box details
                    if (!auth()->user()->is_admin) {
                        $receipt_product_pivot->price = $total_box_cost > 0 ? $total_box_cost : 0;
                        $receipt_product_pivot->total_cost =  $total_box_cost;
                        $receipt_product_pivot->commission =  $total_box_commission;
                    } else {
                        // Admin can override price
                        $receipt_product_pivot->price = $total_box_cost > 0 ? $total_box_cost : 0;
                        $receipt_product_pivot->total_cost =  $total_box_cost;
                        $receipt_product_pivot->commission =  $total_box_commission;
                    }

                    if ($request->extra_commission != null) {
                        $receipt_product_pivot->extra_commission = $request->extra_commission;
                    }
                    $receipt_product_pivot->quantity = $total_box_quantity;
                }

                // Prepare existing PDFs
                $existingPdfs = [];
                if (!empty($receipt_product_pivot->pdf)) {
                    $existingPdfs = json_decode($receipt_product_pivot->pdf, true) ?: [];
                }

                // Remove selected PDFs
                if ($request->has('remove_pdfs')) {
                    $toRemove = (array) $request->input('remove_pdfs');
                    $existingPdfs = array_values(array_filter($existingPdfs, function ($pdfPath) use ($toRemove) {
                        return !in_array($pdfPath, $toRemove);
                    }));
                    foreach ($toRemove as $pdfPath) {
                        if (Storage::exists($pdfPath)) {
                            Storage::delete($pdfPath);
                        }
                    }
                }

                // Append newly uploaded PDFs
                if ($request->hasFile('pdf')) {
                    foreach ($request->file('pdf') as $pdf_raw) {
                        if ($pdf_raw) {
                            $existingPdfs[] = $pdf_raw->store('uploads/receipt_social/pdf');
                        }
                    }
                }

                // Persist PDFs array (or null if empty)
                $receipt_product_pivot->pdf = !empty($existingPdfs) ? json_encode($existingPdfs) : null;

                if ($request->has('previous_photos')) {
                    $photos = $request->previous_photos;
                } else {
                    $photos = array();
                }

                if ($request->has('photos')) {
                    foreach ($request->photos as $key => $photo) {
                        if (isset($photo['photo'])) {
                            $new['photo'] = $photo['photo']->store('uploads/receipt_social/photos');
                            $new['note'] = $photo['note'];
                            array_push($photos, $new);
                        }
                    }
                }

                $receipt_product_pivot->photos = json_encode($photos);

                $receipt_product_pivot->save();

                // Update box details if type is box - ALL products go to ReceiptSocialBoxDetail
                if ($type == 'box') {
                    $baselines = $receipt_product_pivot->boxDetails()
                        ->pluck('stock_baseline_qty', 'receipt_social_product_id');
                    app(InventoryLedger::class)->clearBoxDetails($receipt_product_pivot);

                    // Save new box details - each selected product goes here
                    if ($request->has('box_products') && is_array($request->box_products)) {
                        foreach ($request->box_products as $boxProduct) {
                            if (!empty($boxProduct['product_id']) && !empty($boxProduct['quantity'])) {
                                $boxProd = ReceiptSocialProduct::findOrFail($boxProduct['product_id']);
                                $boxQuantity = (int)$boxProduct['quantity'];
                                // Use box_price if provided, otherwise fall back to regular price
                                $boxPrice = $boxProduct['price'] ?? ($boxProd->box_price ?? $boxProd->price);
                                $boxTotal = $boxQuantity * $boxPrice;

                                // Store each product in ReceiptSocialBoxDetail
                                $boxDetail = new ReceiptSocialBoxDetail();
                                $boxDetail->receipt_social_product_pivot_id = $receipt_product_pivot->id;
                                $boxDetail->receipt_social_product_id = $boxProduct['product_id'];
                                $boxDetail->quantity = $boxQuantity;
                                $boxDetail->stock_baseline_qty = (int) ($baselines[$boxProduct['product_id']] ?? 0);
                                $boxDetail->stock_applied_qty = 0;
                                $boxDetail->price = $boxPrice;
                                $boxDetail->total_cost = $boxTotal;
                                $boxDetail->save();
                            }
                        }
                    }
                }

                // calculate the costing of products in receipt
                $all_receipt_product_pivot = ReceiptSocialProductPivot::where('receipt_social_id', $receipt->id)->get();
                $sum = 0;
                $sum2 = 0;
                $sum3 = 0;
                foreach ($all_receipt_product_pivot as $row) {
                    $sum += $row->total_cost;
                    $sum2 += ($row->commission * $row->quantity);
                    $sum3 += $row->extra_commission;
                }

                // update the main receipt with new costing after calculation of its products
                $receipt->total_cost = $sum;
                $receipt->commission = $sum2;
                $receipt->extra_commission = $sum3;
                if (!$receipt->is_seasoned && isset($product_for_season)) {
                    $receipt->is_seasoned = $product_for_season->product_type == 'season' ? 1 : 0;
                }
                $receipt->save();

                app(InventoryLedger::class)->syncPivot($receipt_product_pivot->fresh(['boxDetails', 'receipt']));

                DB::commit();
            } catch (InventoryException $exception) {
                DB::rollBack();
                alert($exception->getMessage(), '', 'error');
                return redirect()->back()->withInput();
            } catch (\Throwable $exception) {
                DB::rollBack();
                throw $exception;
            }

            // store the receipt social id in session so when redirect to the table open the popup to view products after edit
            session()->put('update_receipt_socail_id', $receipt->id);

            toast(__('flash.global.update_title'), 'success');
            return redirect()->back();
        }
    }

    public function add_product(Request $request)
    {
        if ($request->ajax()) {
            $receipt = ReceiptSocial::findOrFail($request->id);
            $products = ReceiptSocialProduct::where('website_setting_id', $receipt->website_setting_id)->latest()->get();
            $receipt_id = $request->id;
            $order_num = $receipt->order_num;
            return view('admin.receiptSocials.partials.add_product', compact('products', 'receipt_id', 'order_num'));
        } else {
            $receipt = ReceiptSocial::findOrFail($request->receipt_id);

            if (!auth()->user()->is_admin) {
                if ($receipt->playlist_status != 'pending') {
                    alert('لايمكن أضافة منتج في هذه الفاتورة', '', 'error');
                    return redirect()->back();
                }
            }

            DB::beginTransaction();
            try {
                $box_title = '';

                $type = $request->type ?? 'single';
                $receipt_product_pivot = new ReceiptSocialProductPivot();
                $receipt_product_pivot->receipt_social_id = $request->receipt_id;
                $receipt_product_pivot->type = $type;

                if ($type == 'single') {
                    $product = ReceiptSocialProduct::findOrFail($request->product_id);
                    $receipt_product_pivot->receipt_social_product_id = $request->product_id;
                    $receipt_product_pivot->title = $product->name;
                    $receipt_product_pivot->description = $request->description;
                    $receipt_product_pivot->price = $product->price;
                    $receipt_product_pivot->quantity = $request->quantity;
                    $receipt_product_pivot->commission = ($request->quantity *  $product->commission);
                    $receipt_product_pivot->total_cost = ($request->quantity * $product->price);

                    $product_for_season = $product;
                } else {
                    // Box type - ONE pivot record, all products go to ReceiptSocialBoxDetail
                    // Box pivot does NOT reference a single product - it's a container
                    $receipt_product_pivot->receipt_social_product_id = null;
                    $receipt_product_pivot->title = 'بوكس';
                    $receipt_product_pivot->description = $request->description;

                    // Calculate totals from box details ONLY
                    $total_box_cost = 0;
                    $total_quantity = 0;
                    $total_box_commission = 0;

                    if ($request->has('box_products') && is_array($request->box_products)) {
                        $boxProducts = $request->box_products;
                        $lastBox = end($boxProducts);
                        foreach ($request->box_products as $boxProduct) {
                            if (!empty($boxProduct['product_id']) && !empty($boxProduct['quantity'])) {
                                $boxProd = ReceiptSocialProduct::findOrFail($boxProduct['product_id']);
                                // Check if current one is last
                                $isLast = ($boxProduct === $lastBox);
                                $box_title .= $boxProd->name . ($isLast ? '' : ' + ');
                                $boxQuantity = (int)$boxProduct['quantity'];
                                $total_quantity += $boxQuantity;
                                // Use box_price if provided, otherwise fall back to regular price
                                $boxPrice = $boxProduct['price'] ?? ($boxProd->box_price ?? $boxProd->price);
                                $boxTotal = $boxQuantity * $boxPrice;

                                $total_box_cost += $boxTotal;
                                $total_box_commission += ($boxQuantity * ($boxProd->commission ?? 0));

                                if (!isset($product_for_season)) {
                                    $product_for_season = $boxProd;
                                }
                            }
                        }
                    }

                    // Set pivot totals based on calculated box details
                    $receipt_product_pivot->quantity = $total_quantity;
                    $receipt_product_pivot->price = $total_box_cost;
                    $receipt_product_pivot->total_cost = $total_box_cost;
                    $receipt_product_pivot->commission = $total_box_commission;
                    $receipt_product_pivot->title = $box_title;
                }

                if ($request->hasFile('pdf')) {
                    $pdfs = array();
                    foreach ($request->pdf as $key => $pdf_raw) {
                        $pdfs[] = $pdf_raw->store('uploads/receipt_social/pdf');
                    }
                    $receipt_product_pivot->pdf = json_encode($pdfs);
                }

                $photos = array();

                if ($request->has('photos')) {
                    foreach ($request->photos as $key => $photo) {
                        if (isset($photo['photo'])) {
                            $photos[$key]['photo'] = $photo['photo']->store('uploads/receipt_social/photos');
                            $photos[$key]['note'] = $photo['note'];
                        }
                    }
                    $receipt_product_pivot->photos = json_encode($photos);
                }

                $receipt_product_pivot->save();

                // Save box details if type is box - ALL products go to ReceiptSocialBoxDetail
                if ($type == 'box' && $request->has('box_products') && is_array($request->box_products)) {
                    foreach ($request->box_products as $boxProduct) {
                        if (!empty($boxProduct['product_id']) && !empty($boxProduct['quantity'])) {
                            $boxProd = ReceiptSocialProduct::findOrFail($boxProduct['product_id']);
                            $boxQuantity = (int)$boxProduct['quantity'];
                            // Use box_price if provided, otherwise fall back to regular price
                            $boxPrice = $boxProduct['price'] ?? ($boxProd->box_price ?? $boxProd->price);
                            $boxTotal = $boxQuantity * $boxPrice;

                            // Store each product in ReceiptSocialBoxDetail
                            $boxDetail = new ReceiptSocialBoxDetail();
                            $boxDetail->receipt_social_product_pivot_id = $receipt_product_pivot->id;
                            $boxDetail->receipt_social_product_id = $boxProduct['product_id'];
                            $boxDetail->quantity = $boxQuantity;
                            $boxDetail->price = $boxPrice;
                            $boxDetail->total_cost = $boxTotal;
                            $boxDetail->save();
                        }
                    }
                }

                $receipt_products = ReceiptSocialProductPivot::where('receipt_social_id', $request->receipt_id)->get();
                $sum = 0;
                $sum2 = 0;
                $sum3 = 0;
                foreach ($receipt_products as $row) {
                    $sum += $row->total_cost;
                    $sum2 += $row->commission;
                    $sum3 += $row->extra_commission;
                }
                $receipt->total_cost = $sum;
                $receipt->commission = $sum2;
                $receipt->extra_commission = $sum3;
                if (!$receipt->is_seasoned && isset($product_for_season)) {
                    $receipt->is_seasoned = $product_for_season->product_type == 'season' ? 1 : 0;
                }

                $isFreeShopifyShipping = !empty($receipt->shopify_id) && (float) $receipt->shipping_country_cost == 0.0;
                if (!$isFreeShopifyShipping && isset($product_for_season) && $product_for_season->has_shipping_offer) {
                    $zone = Zone::whereHas('countries', function ($q) use ($receipt) {
                        $q->where('country_id', $receipt->shipping_country_id);
                    })->first();
                    if ($zone) {
                        $receipt->shipping_country_cost = $zone->delivery_cost_offer;
                    }
                }
                $receipt->save();
                app(InventoryLedger::class)->syncPivot($receipt_product_pivot->fresh(['boxDetails', 'receipt']));
                DB::commit();
            } catch (InventoryException $exception) {
                DB::rollBack();
                alert($exception->getMessage(), '', 'error');
                return redirect()->back()->withInput();
            } catch (\Throwable $exception) {
                DB::rollBack();
                throw $exception;
            }
            if ($request->has('add_more')) {
                session()->put('store_receipt_socail_id', $receipt->id);
                session()->put('update_receipt_socail_id', null);
            }
            if ($request->has('save_close')) {
                session()->put('store_receipt_socail_id', null);
                session()->put('update_receipt_socail_id', $receipt->id);
            }
            toast(__('flash.global.success_title'), 'success');
            return redirect()->back();
        }
    }

    public function index(Request $request)
    {
        abort_if(Gate::denies('receipt_social_access'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        $cacheTtl = config('panel.cache_time_medium', 3600);

        // Create-receipt modal still needs website radios on first paint.
        $websites = Cache::remember(ReceiptSocialIndexCache::WEBSITES, $cacheTtl, function () {
            return WebsiteSetting::pluck('site_name', 'id');
        });

        if ($request->has('cancel_popup')) {
            session()->put('store_receipt_socail_id', null);
            session()->put('update_receipt_socail_id', null);
        }

        $enable_multiple_form_submit = true;

        $currentCreatorShift = EmployeeShift::where('user_id', auth()->user()->id)
            ->where('type', 'creator')
            ->where('status', 'open')
            ->latest('started_at')
            ->first();

        [$receipts, $filters] = $this->buildReceiptSocialIndexQuery($request, true);
        extract($filters, EXTR_SKIP);

        if ($request->has('download')) {
            return Excel::download(new ReceiptSocialExport($receipts->with('receiptsReceiptSocialProducts')->get()), 'social_receipts_(' . $from_date . ')_(' . $to_date . ')_(' . $request->client_name . ').xlsx');
        }

        if ($request->has('download_delivery_fedex')) {
            return Excel::download(new ReceiptSocialDeliveryExport($receipts->with('receiptsReceiptSocialProducts')->get(), 'fedex'), 'social_receipts_delivery_(' . $from_date . ')_(' . $to_date . ')_(' . $request->client_name . ').xlsx');
        }

        if ($request->has('download_delivery_smsa')) {
            return Excel::download(new ReceiptSocialDeliveryExport($receipts->with('receiptsReceiptSocialProducts')->get(), 'smsa'), 'social_receipts_delivery_(' . $from_date . ')_(' . $to_date . ')_(' . $request->client_name . ').xlsx');
        }

        if ($request->has('print')) {
            $receipts = $receipts->with('receiptsReceiptSocialProducts', 'designer', 'manufacturer', 'preparer', 'shipmenter')->get();
            foreach ($receipts as $receipt) {
                $receipt->printing_times += 1;
                $receipt->save();
            }
            return view('admin.receiptSocials.print', compact('receipts'));
        }


        // Defer heavy SUM aggregations — loaded via AJAX when stats panel is opened
        $statistics = [
            'total_total_cost_without_deposit' => 0,
            'total_shipping_country_cost' => 0,
            'total_deposit' => 0,
            'total_total_cost' => 0,
            'total_grand_total' => 0,
        ];
        $statisticsDeferred = Gate::allows('statistics_receipts');

        $seasons = !empty($season_ids)
            ? Season::whereIn('id', (array) $season_ids)->get()
            : collect();
        $receiptSocialProducts = !empty($selectedProducts)
            ? ReceiptSocialProduct::whereIn('id', (array) $selectedProducts)->get(['id', 'name'])
            : collect();

        $receipts = $receipts->orderBy('quickly', 'desc')->orderBy('quickly_return', 'desc')->orderBy('client_review', 'desc')->orderBy('created_at', 'desc')->paginate(15);

        if ($request->has('new_design')) {
            return view('admin.receiptSocials.index_modern', compact(
                'statistics',
                'receipts',
                'done',
                'client_type',
                'exclude',
                'enable_multiple_form_submit',
                'delivery_status',
                'payment_status',
                'sent_to_delivery',
                'social_id',
                'websites',
                'website_setting_id',
                'total_cost',
                'country_id',
                'returned',
                'date_type',
                'phone',
                'client_name',
                'order_num',
                'deleted',
                'product_type',
                'quickly',
                'playlist_status',
                'description',
                'include',
                'deposit_type',
                'supplied',
                'isShopify',
                'zone_id',
                'delivery_man_id',
                'staff_id',
                'from',
                'to',
                'from_date',
                'to_date',
                'confirm',
                'financial_account_id',
                'general_search',
                'receiptSocialProducts',
                'selectedProducts',
                'has_followup',
                'shopify_order_num',
                'tracking_number',
                'status_code',
                'quickly_return',
                'utm',
                'seasons',
                'season_ids',
                'currentCreatorShift',
                'statisticsDeferred'
            ));
        }

        return view('admin.receiptSocials.index', compact(
            'statistics',
            'receipts',
            'done',
            'client_type',
            'exclude',
            'enable_multiple_form_submit',
            'delivery_status',
            'payment_status',
            'sent_to_delivery',
            'social_id',
            'websites',
            'website_setting_id',
            'total_cost',
            'country_id',
            'returned',
            'date_type',
            'phone',
            'client_name',
            'order_num',
            'deleted',
            'product_type',
            'quickly',
            'playlist_status',
            'description',
            'include',
            'deposit_type',
            'supplied',
            'isShopify',
            'zone_id',
            'delivery_man_id',
            'staff_id',
            'from',
            'to',
            'from_date',
            'to_date',
            'confirm',
            'financial_account_id',
            'general_search',
            'receiptSocialProducts',
            'selectedProducts',
            'has_followup',
            'shopify_order_num',
            'tracking_number',
            'status_code',
            'quickly_return',
            'utm',
            'seasons',
            'season_ids',
            'currentCreatorShift',
            'statisticsDeferred'
        ));
    }


    public function filterOptions(Request $request)
    {
        abort_if(Gate::denies('receipt_social_access'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        $tab = $request->get('tab', 'basic');
        $cacheTtl = config('panel.cache_time_medium', 3600);

        if ($tab === 'basic') {
            $staffs = Cache::remember(ReceiptSocialIndexCache::STAFFS, $cacheTtl, function () {
                return User::whereIn('user_type', ['staff', 'admin'])->get(['id', 'name', 'user_type']);
            });
            $websites = Cache::remember(ReceiptSocialIndexCache::WEBSITES, $cacheTtl, function () {
                return WebsiteSetting::pluck('site_name', 'id');
            });

            return response()->json([
                'websites' => collect($websites)->map(fn ($name, $id) => ['id' => $id, 'name' => $name])->values(),
                'staffs' => $staffs->map(fn ($staff) => ['id' => $staff->id, 'name' => $staff->name])->values(),
            ]);
        }

        if ($tab === 'financial') {
            $financialAccounts = Cache::remember(ReceiptSocialIndexCache::FINANCIAL_ACCOUNTS, $cacheTtl, function () {
                return FinancialAccount::get(['id', 'account', 'description']);
            });

            return response()->json([
                'financial_accounts' => $financialAccounts->map(fn ($account) => [
                    'id' => $account->id,
                    'name' => trim($account->account . ' - ' . $account->description, ' -'),
                ])->values(),
            ]);
        }

        if ($tab === 'dates') {
            $seasons = Cache::remember(ReceiptSocialIndexCache::SEASONS, $cacheTtl, function () {
                return Season::orderByDesc('year')->orderByDesc('start_date')->get();
            });

            return response()->json([
                'seasons' => $seasons->map(fn ($season) => [
                    'id' => $season->id,
                    'name' => $season->display_name . ' (' . $season->start_date . ' - ' . $season->end_date . ')',
                ])->values(),
            ]);
        }

        if ($tab === 'advanced') {
            $deliveryMans = Cache::remember(ReceiptSocialIndexCache::DELIVERY_MANS, $cacheTtl, function () {
                return User::whereIn('user_type', ['delivery_man', 'courier'])->get(['id', 'name', 'user_type']);
            });
            $countries = Cache::remember(ReceiptSocialIndexCache::COUNTRIES, $cacheTtl, function () {
                return Country::where('status', 1)->get(['id', 'name', 'type', 'cost'])->groupBy('type');
            });
            $zones = Cache::remember(ReceiptSocialIndexCache::ZONES, $cacheTtl, function () {
                return Zone::all(['id', 'name']);
            });
            $socials = Cache::remember(ReceiptSocialIndexCache::SOCIALS, $cacheTtl, function () {
                return Social::all(['id', 'name']);
            });

            $countryGroups = [];
            foreach (['districts' => __('Districts'), 'countries' => __('Countries'), 'metro' => __('Metro')] as $type => $label) {
                if (!isset($countries[$type])) {
                    continue;
                }
                $countryGroups[] = [
                    'label' => $label,
                    'items' => collect($countries[$type])->map(fn ($country) => [
                        'id' => $country->id,
                        'name' => $country->name . ' - ' . dashboard_currency($country->cost),
                    ])->values(),
                ];
            }

            return response()->json([
                'delivery_mans' => $deliveryMans->map(fn ($user) => ['id' => $user->id, 'name' => $user->name])->values(),
                'country_groups' => $countryGroups,
                'zones' => $zones->map(fn ($zone) => ['id' => $zone->id, 'name' => $zone->name])->values(),
                'socials' => $socials->map(fn ($social) => ['id' => $social->id, 'name' => $social->name])->values(),
            ]);
        }

        return response()->json(['message' => 'Invalid filter tab'], 422);
    }

    public function filterProducts(Request $request)
    {
        abort_if(Gate::denies('receipt_social_access'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        $term = trim((string) $request->get('q', ''));
        if (mb_strlen($term) < 3) {
            return response()->json(['results' => []]);
        }

        $products = ReceiptSocialProduct::query()
            ->select('id', 'name')
            ->where('name', 'like', '%' . $term . '%')
            ->orderBy('name')
            ->limit(30)
            ->get();

        return response()->json([
            'results' => $products->map(fn ($product) => [
                'id' => $product->id,
                'text' => $product->name,
            ])->values(),
        ]);
    }

    public function statistics(Request $request)
    {
        abort_if(Gate::denies('receipt_social_access'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        abort_if(Gate::denies('statistics_receipts'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        [$receipts] = $this->buildReceiptSocialIndexQuery($request, false);
        $statistics = $this->calculateReceiptSocialStatistics($receipts);

        return response()->json([
            'total_deposit' => round((float) $statistics['total_deposit']),
            'total_total_cost' => round((float) $statistics['total_total_cost']),
            'total_total_cost_without_deposit' => round((float) $statistics['total_total_cost_without_deposit']),
            'total_shipping_country_cost' => round((float) $statistics['total_shipping_country_cost']),
            'total_grand_total' => round((float) $statistics['total_grand_total']),
        ]);
    }


    public function send_to_wasla(Request $request)
    {
        $receipt = ReceiptSocial::findOrFail($request->row_id);
        $company_id = Auth::user()->wasla_company_id;

        $receipt_products_pivot = ReceiptSocialProductPivot::where('receipt_social_id', $request->row_id)->orderBy('updated_at', 'desc')->get();

        $description = '';
        $note = '';
        foreach ($receipt_products_pivot as $raw) {
            $description .= $raw->title;
            $description .= ' <br> ';

            $note .= $raw->description;
            $note .= ' <br> ';
        }

        $data = [
            //from receipt
            'company_id' => $company_id,
            'receiver_name' => $receipt->client_name,
            'phone_1' => $receipt->phone_number,
            'phone_2' => $receipt->phone_number_2,
            'address' => $receipt->shipping_address,
            'description' => $description,
            'note' => $note,
            'receipt_code' => $receipt->order_num,

            //from form
            'district' => $request->district,
            'type' => $request->type,
            'cost' => $request->cost,
            'in_return_case' => $request->in_return_case,
            'country_id' => $request->country_id,
            'status' => $request->status,
        ];

        $waslaController = new WaslaController;
        $response = $waslaController->store_order($data);

        if ($response) {
            if ($response['errNum'] == 200) {
                $receipt->send_to_delivery_date = date(config('panel.date_format') . ' ' . config('panel.time_format'));
                $receipt->delivery_status = 'on_delivery';
                $receipt->save();
                alert('تم أرسال الأوردر لواصلة بنجاح');
            } elseif ($response['errNum'] == 401) {
                alert('', $response['msg'], 'error');
            } else {
                alert('SomeThing Went Wrong000', '', 'error');
            }
        } else {
            alert('SomeThing Went Wrong', '', 'error');
        }
        return redirect()->route('admin.receipt-socials.index');
    }

    public function create(Request $request)
    {
        abort_if(Gate::denies('receipt_social_create'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        $shipping_countries = Country::select('cost', 'name', 'id')->get();

        $socials = Social::pluck('name', 'id');

        $financial_accounts = FinancialAccount::where('active', 1)->get();

        $previous_data = searchByPhone($request->phone_number);

        $website_setting_id = $request->website_setting_id;

        $websites = WebsiteSetting::pluck('site_name', 'id');

        $adAccounts = AdsAccount::where('type', 'messages')->get();

        $adAccountDetails = AdsAccountDetail::with('parentRecursive', 'parent')->whereIn('ad_account_id', $adAccounts->pluck('id'))->where('type', 'ad')->get();

        return view('admin.receiptSocials.create', compact('shipping_countries', 'socials', 'previous_data', 'websites', 'website_setting_id', 'financial_accounts', 'adAccountDetails'));
    }

    public function store(StoreReceiptSocialRequest $request)
    {
        $receiptSocial = ReceiptSocial::create($request->all());
        $receiptSocial->socials()->sync($request->input('socials', []));

        if ($request->ad_id && $request->ad_id != '') {
            $adAccountDetail = AdsAccountDetail::findOrFail($request->ad_id);
            $adHistory = getAdHistoryForMessagesOrders($adAccountDetail, date('Y-m-d'));
        } else {
            $adAccount = AdsAccount::find(1);
            $adHistory = getAdHistoryForOrganicOrders($adAccount, 'receipt-social', date('Y-m-d'));
        }
        $receiptSocial->ad_history_id = $adHistory->id;
        $receiptSocial->save();

        RecalculateAdsAccountHistory::dispatch($adHistory);

        // store the receipt social id in session so when redirect to the table open the popup to add products
        session()->put('store_receipt_socail_id', $receiptSocial->id);

        toast(__('flash.global.success_title'), 'success');
        return redirect()->route('admin.receipt-socials.index');
    }

    public function edit(ReceiptSocial $receiptSocial)
    {
        abort_if(Gate::denies('receipt_social_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $site_settings = get_site_setting();

        $shipping_countries = Country::select('cost', 'name', 'id')->get();

        $socials = Social::pluck('name', 'id');

        $financial_accounts = FinancialAccount::where('active', 1)->get();

        $adAccounts = AdsAccount::where('type', 'messages')->get();

        $adAccountDetails = AdsAccountDetail::with('parentRecursive', 'parent')->whereIn('ad_account_id', $adAccounts->pluck('id'))->where('type', 'ad')->get();

        $receiptSocial->load('delivery_man', 'shipping_country', 'socials');

        if ($site_settings->delivery_system == 'wasla') {
            $waslaController = new WaslaController;
            $response = $waslaController->countries();
        } else {
            $response = '';
        }

        return view('admin.receiptSocials.edit', compact('receiptSocial', 'shipping_countries', 'socials', 'site_settings', 'response', 'financial_accounts', 'adAccountDetails'));
    }

    public function update(UpdateReceiptSocialRequest $request, ReceiptSocial $receiptSocial)
    {
        if (!auth()->user()->is_admin) {
            if ($receiptSocial->playlist_status != 'pending') {
                alert('لايمكن التعديل في هذه الفاتورة', '', 'error');
                return redirect()->back();
            }
        }


        $oldAdHistory = AdsAccountHistory::find($receiptSocial->ad_history_id);
        $oldAdAccountId = $oldAdHistory->ad_account_detail_id ?? null;

        if ($request->ad_id != $oldAdAccountId) {
            if ($oldAdHistory) {
                RecalculateAdsAccountHistory::dispatch($oldAdHistory);
            }
            $createdAt = $receiptSocial->created_at ? Carbon::createFromFormat(config('panel.date_format') . ' ' . config('panel.time_format'), $receiptSocial->created_at)->format('Y-m-d H:i:s') : null;
            $date = explode(' ', $createdAt)[0];
            if ($request->ad_id && $request->ad_id != '') {
                $adAccountDetail = AdsAccountDetail::findOrFail($request->ad_id);
                $adHistory = getAdHistoryForMessagesOrders($adAccountDetail, $date);
            } else {
                $adAccount = AdsAccount::find(1);
                $adHistory = getAdHistoryForOrganicOrders($adAccount, 'receipt-social', $date);
            }
            $receiptSocial->ad_history_id = $adHistory->id;
            $receiptSocial->save();

            RecalculateAdsAccountHistory::dispatch($adHistory);
        }

        $receiptSocial->update($request->all());
        $receiptSocial->socials()->sync($request->input('socials', []));

        toast(__('flash.global.update_title'), 'success');

        if ($request->has('refresh')) {
            return redirect()->route('admin.receipt-socials.edit', $receiptSocial->id);
        }
        return redirect()->route('admin.receipt-socials.index');
    }

    public function show(ReceiptSocial $receiptSocial)
    {
        abort_if(Gate::denies('receipt_social_show'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        $receiptSocial->load('staff', 'designer', 'preparer', 'manufacturer', 'shipmenter', 'delivery_man', 'shipping_country', 'socials', 'receiptsReceiptSocialProducts');

        return view('admin.receiptSocials.show', compact('receiptSocial'));
    }

    public function destroy($id)
    {
        abort_if(Gate::denies('receipt_social_delete'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        $receiptSocial = ReceiptSocial::withTrashed()->find($id);
        if ($receiptSocial->playlist_status != 'pending') {
            if (!auth()->user()->is_admin) {
                alert('Cant delete', 'Contact Ur Adminstrator', 'warning');
                return 1;
            }
        }
        try {
            DB::transaction(function () use ($receiptSocial) {
                app(InventoryLedger::class)->releaseReceipt($receiptSocial, [
                    'allow_negative' => true,
                    'allow_unmapped' => true,
                ]);

                if ($receiptSocial->deleted_at != null) {
                    $receiptSocial->forceDelete();
                } else {
                    $receiptSocial->delete();
                }
            });
        } catch (InventoryException $exception) {
            alert($exception->getMessage(), '', 'error');
            return 1;
        }

        alert(__('flash.deleted'), '', 'success');

        return 1;
    }

    public function restore($id)
    {
        abort_if(Gate::denies('receipt_social_restore'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        $receiptSocial = ReceiptSocial::withTrashed()->find($id);

        try {
            DB::transaction(function () use ($receiptSocial) {
                $receiptSocial->restore();
                $receiptSocial->refresh();
                if (! $receiptSocial->inventory_reversed) {
                    app(InventoryLedger::class)->reapplyReceipt($receiptSocial);
                }
            });
        } catch (InventoryException $exception) {
            alert($exception->getMessage(), '', 'error');
            return redirect()->back();
        }

        alert(__('flash.restored'), '', 'success');

        return redirect()->route('admin.receipt-socials.index');
    }

    public function customerReport()
    {
        return Excel::download(new CustomerReportExport(), 'customer_report.xlsx');
    }

    public function customerChart()
    {
        // Get all receipts and group by phone number to count orders per customer
        $customerOrders = ReceiptSocial::select('phone_number', DB::raw('count(*) as order_count'))
            ->whereNotNull('phone_number')
            ->groupBy('phone_number')
            ->having('order_count', '>', 1)
            ->get()
            ->groupBy('order_count')
            ->map(function ($group) {
                return $group->count();
            });

        // Prepare data for chart
        $labels = [];
        $values = [];

        // Sort by order count
        $customerOrders = $customerOrders->sortKeys();

        foreach ($customerOrders as $orderCount => $customerCount) {
            $labels[] = $orderCount . ' طلبات';
            $values[] = $customerCount;
        }

        return response()->json([
            'labels' => $labels,
            'values' => $values
        ]);
    }

    public function getAirwayBillPdf(Request $request, $id)
    {
        $receipt = ReceiptSocial::findOrFail($id);

        // Find the airway bill for this receipt
        $airwayBill = EgyptExpressAirwayBill::where('model_type', ReceiptSocial::class)
            ->where('model_id', $receipt->id)
            ->where('is_successful', true)
            ->latest()
            ->first();

        if (!$airwayBill) {
            return response()->json([
                'success' => false,
                'message' => 'Airway bill PDF not found for this receipt'
            ], 404);
        }

        $pdfPath = $airwayBill->airwaybillpdf;

        if (!$pdfPath || !is_file($pdfPath)) {
            $pdfPath = $airwayBill->airway_bill_number
                ? app(EgyptExpressService::class)->restoreAirwayBillPdf($airwayBill)
                : null;
        }

        if (!$pdfPath) {
            return response()->json([
                'success' => false,
                'message' => 'Airway bill PDF is unavailable'
            ], 404);
        }

        // Return the PDF file for download
        if ($request->has('download')) {
            return response()->download($pdfPath, 'airwaybill-' . ($airwayBill->airway_bill_number ?? $receipt->id) . '.pdf');
        }

        // Return PDF for viewing/printing
        return response()->file($pdfPath, [
            'Content-Type' => 'application/pdf',
        ]);
    }
}
