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
use Illuminate\Support\Facades\Gate;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\ShiftService;

class ReceiptSocialController extends Controller
{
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

        $staffs = User::whereIn('user_type', ['staff', 'admin'])->get();
        $delivery_mans = User::whereIn('user_type', ['delivery_man', 'courier'])->get();
        $socials = Social::all();
        $seasons = Season::orderByDesc('year')->orderByDesc('start_date')->get();
        $countries = Country::where('status', 1)->get()->groupBy('type');
        $websites = WebsiteSetting::pluck('site_name', 'id');
        $financial_accounts = FinancialAccount::get();
        $receiptSocialProducts = ReceiptSocialProduct::all();
        $zones = Zone::all();

        if ($request->has('cancel_popup')) {
            session()->put('store_receipt_socail_id', null);
            session()->put('update_receipt_socail_id', null);
        }

        $phone = null;
        $client_name = null;
        $order_num = null;
        $client_type = null;
        $delivery_status = null;
        $payment_status = null;
        $staff_id = null;
        $delivery_man_id = null;
        $from = null;
        $to = null;
        $from_date = null;
        $to_date = null;
        $date_type = null;
        $social_id = null;
        $exclude = null;
        $include = null;
        $sent_to_delivery = null;
        $confirm = null;
        $quickly = null;
        $done = null;
        $supplied = null;
        $returned = null;
        $country_id = null;
        $playlist_status = null;
        $description = null;
        $deleted = null;
        $deposit_type = null;
        $total_cost = null;
        $financial_account_id = null;
        $website_setting_id = null;
        $product_type = null;
        $isShopify = null;
        $isHold = null;
        $enable_multiple_form_submit = true;
        $general_search = null;
        $selectedProducts = null;
        $zone_id = null;
        $has_followup = null;
        $shopify_order_num = null;
        $tracking_number = null;
        $status_code = null;
        $quickly_return = null;
        $utm = null;
        $season_ids = null;


        $currentCreatorShift = EmployeeShift::where('user_id', auth()->user()->id)
            ->where('type', 'creator')
            ->where('status', 'open')
            ->latest('started_at')
            ->first();

        if (request('deleted')) {
            abort_if(Gate::denies('soft_delete'), Response::HTTP_FORBIDDEN, '403 Forbidden');
            $deleted = 1;
            $receipts = ReceiptSocial::with(['staff:id,name', 'delivery_man:id,name', 'socials', 'shipping_country', 'financial_account'])->withCount('receiptsReceiptSocialProducts')->withCount('followups')->onlyTrashed();
        } else {
            $receipts = ReceiptSocial::with(['staff:id,name', 'delivery_man:id,name', 'socials', 'shipping_country', 'financial_account'])->withCount('receiptsReceiptSocialProducts')->withCount('followups');
        }
        if ($request->general_search != null) {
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
            $shopify_order_num = $request->shopify_order_num;
            $receipts = $receipts->where('shopify_order_num', 'like', '%' . $shopify_order_num . '%');
        }
        if ($request->tracking_number != null) {
            $tracking_number = $request->tracking_number;
            $receipts = $receipts->where('tracking_number', 'like', '%' . $tracking_number . '%');
        }
        if ($request->selectedProducts != null) {
            $selectedProducts = $request->selectedProducts;
            $receipts = $receipts->whereHas('receiptsReceiptSocialProducts', function ($query) use ($selectedProducts) {
                $query->whereIn('receipt_social_product_id', $selectedProducts);
            });
        }

        if ($request->client_type != null) {
            $receipts = $receipts->where('client_type', $request->client_type);
            $client_type = $request->client_type;
        }
        if ($request->has_followup != null) {
            $has_followup = $request->has_followup;
            if ($has_followup == 1) {
                $receipts = $receipts->whereHas('followups');
            } else {
                $receipts = $receipts->whereDoesntHave('followups');
            }
        }
        if ($request->status_code != null) {
            $status_code = $request->status_code;
            if ($status_code == 'other') {
                $receipts = $receipts->whereNotIn('status_code', ['OFD', 'POD', 'AH']);
            } else {
                $receipts = $receipts->where('status_code', $status_code);
            }
        }
        if ($request->utm != null) {
            $utm = $request->utm;
            $receipts = $receipts->where('utm_details', 'like', '%' . $utm . '%');
        }
        if ($request->quickly_return != null) {
            $quickly_return = $request->quickly_return;
            if ($quickly_return == 1) {
                $receipts = $receipts->where('quickly_return', 1);
            } else {
                $receipts = $receipts->where('quickly_return', 0);
            }
        }
        if ($request->country_id != null) {
            $country_id = $request->country_id;
            $receipts = $receipts->where('shipping_country_id', $country_id);
        }
        if ($request->isHold != null) {
            $isHold = $request->isHold;
            $receipts = $receipts->where('hold', $isHold);
        }
        if ($request->zone_id != null) {
            $zone_id = $request->zone_id;
            $zone = Zone::with('countries')->find($zone_id);
            $receipts = $receipts->whereIn('shipping_country_id', $zone->countries->pluck('id'));
        }
        if ($request->isShopify != null) {
            $isShopify = $request->isShopify;
            if ($isShopify == 1) {
                $receipts = $receipts->whereNotNull('shopify_id');
            } else {
                $receipts = $receipts->whereNull('shopify_id');
            }
        }

        if ($request->sent_to_delivery != null) {
            $sent_to_delivery = $request->sent_to_delivery;
            if ($sent_to_delivery) {
                $receipts = $receipts->whereNotNull('send_to_delivery_date');
            } else {
                $receipts = $receipts->whereNull('send_to_delivery_date');
            }
        }

        if ($request->product_type != null) {
            $product_type = $request->product_type;
            if ($product_type == 1) {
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
            $social_id = $request->social_id;
            $GLOBALS['social_id'] = $social_id;
            $receipts = $receipts->whereHas('socials', function ($q) {
                $q->where('id', $GLOBALS['social_id']);
            });
        }

        if ($request->deposit_type != null) {
            $receipts = $receipts->where('deposit_type', $request->deposit_type);
            $deposit_type = $request->deposit_type;
        }

        if ($request->total_cost != null) {
            $receipts = $receipts->where('total_cost', '>=', $request->total_cost);
            $total_cost = $request->total_cost;
        }

        if ($request->financial_account_id != null) {
            $receipts = $receipts->where('financial_account_id', $request->financial_account_id);
            $financial_account_id = $request->financial_account_id;
        }

        if ($request->done != null) {
            $receipts = $receipts->where('done', $request->done);
            $done = $request->done;
        }

        if ($request->supplied != null) {
            $receipts = $receipts->where('supplied', $request->supplied);
            $supplied = $request->supplied;
        }

        if ($request->confirm != null) {
            $receipts = $receipts->where('confirm', $request->confirm);
            $confirm = $request->confirm;
        }

        if ($request->returned != null) {
            $receipts = $receipts->where('returned', $request->returned);
            $returned = $request->returned;
        }

        if ($request->playlist_status != null) {
            $receipts = $receipts->where('playlist_status', $request->playlist_status);
            $playlist_status = $request->playlist_status;
        }
        if ($request->quickly != null) {
            $receipts = $receipts->where('quickly', $request->quickly);
            $quickly = $request->quickly;
        }

        if ($request->staff_id != null) {
            $receipts = $receipts->where('staff_id', $request->staff_id);
            $staff_id = $request->staff_id;
        }

        if ($request->website_setting_id != null) {
            $receipts = $receipts->where('website_setting_id', $request->website_setting_id);
            $website_setting_id = $request->website_setting_id;
        }

        if ($request->delivery_man_id != null) {
            $receipts = $receipts->where('delivery_man_id', $request->delivery_man_id);
            $delivery_man_id = $request->delivery_man_id;
        }

        if ($request->description != null) {
            $description = $request->description;
            $receipts = $receipts->whereHas('receiptsReceiptSocialProducts', function ($query) use ($description) {
                $query->where('description', 'like', '%' . $description . '%');
            });
        }
        if ($request->phone != null) {
            global $phone;
            $phone = $request->phone;
            $receipts = $receipts->where(function ($query) {
                $query->where('phone_number', 'like', '%' . $GLOBALS['phone'] . '%')
                    ->orWhere('phone_number_2', 'like', '%' . $GLOBALS['phone'] . '%');
            });
        }
        if ($request->client_name != null) {
            $receipts = $receipts->where('client_name', 'like', '%' . $request->client_name . '%');
            $client_name = $request->client_name;
        }
        if ($request->order_num != null) {
            $receipts = $receipts->where('order_num', 'like', '%' . $request->order_num . '%');
            $order_num = $request->order_num;
        }
        if ($request->delivery_status != null) {
            $receipts = $receipts
                ->where('delivery_status', $request->delivery_status);
            $delivery_status = $request->delivery_status;
        }
        if ($request->payment_status != null) {
            $receipts = $receipts
                ->where('payment_status', $request->payment_status);
            $payment_status = $request->payment_status;
        }
        if ($request->from != null && $request->to != null) {
            $from = $request->from;
            $to = $request->to;
            $receipts = $receipts->whereBetween('order_num', ['receipt-social#' . $from,  'receipt-social#' . $to]);
        }
        if ($request->from_date != null && $request->to_date != null && $request->date_type != null) {
            $from_date = \Carbon\Carbon::createFromFormat(config('panel.date_format') . ' ' . config('panel.time_format'), $request->from_date . ' ' . '12:00 am')->format('Y-m-d H:i:s');
            $to_date = \Carbon\Carbon::createFromFormat(config('panel.date_format') . ' ' . config('panel.time_format'), $request->to_date . ' ' . '11:59 pm')->format('Y-m-d H:i:s');
            $date_type = $request->date_type;
            $receipts = $receipts->whereBetween($date_type, [$from_date, $to_date]);
        }
        if ($request->season_ids != null) {
            $season_ids = array_filter((array) $request->season_ids);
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
            $exclude = $request->exclude;
            foreach (explode(',', $exclude) as $exc) {
                $exclude2[] = $exc;
            }
            $receipts = $receipts->where(function ($query) use ($exclude2) {
                for ($i = 0; $i < count($exclude2); $i++) {
                    $query->orwhere('order_num', 'not like',  '%' . $exclude2[$i] . '%');
                }
            });
        }
        if ($request->include != null) {
            $include = $request->include;
            foreach (explode(',', $include) as $inc) {
                foreach (explode(' ', $inc) as $inccc) {
                    $include2[] = $inccc;
                }
            }
            $receipts = $receipts->where(function ($query) use ($include2) {
                for ($i = 0; $i < count($include2); $i++) {
                    $query->orwhere('order_num', 'like',  '%#' . $include2[$i]);
                }
            });
        }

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


        // Clone the query for statistics
        $statisticsQuery = clone $receipts;

        // Perform all aggregations in a single query
        $statisticsData = $statisticsQuery->selectRaw('
                SUM(commission) as total_commission,
                SUM(extra_commission) as total_extra_commission,
                SUM(shipping_country_cost) as total_shipping_country_cost,
                SUM(deposit) as total_deposit,
                SUM(total_cost) as total_total_cost,
                SUM(discounted_amount) as total_discounted_amount
            ')->first();

        $statistics = [
            'total_total_cost_without_deposit' => $statisticsData->total_total_cost + $statisticsData->total_extra_commission - $statisticsData->total_deposit - $statisticsData->total_discounted_amount,
            'total_shipping_country_cost' => $statisticsData->total_shipping_country_cost,
            'total_deposit' => $statisticsData->total_deposit,
            'total_total_cost' => $statisticsData->total_total_cost + $statisticsData->total_extra_commission - $statisticsData->total_discounted_amount,
            'total_grand_total' => $statisticsData->total_total_cost + $statisticsData->total_extra_commission - $statisticsData->total_discounted_amount + $statisticsData->total_shipping_country_cost - $statisticsData->total_deposit,
        ];

        $receipts = $receipts->orderBy('quickly', 'desc')->orderBy('quickly_return', 'desc')->orderBy('client_review', 'desc')->orderBy('created_at', 'desc')->paginate(15);

        if ($request->has('new_design')) {
            return view('admin.receiptSocials.index_modern', compact(
                'countries',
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
                'financial_accounts',
                'product_type',
                'quickly',
                'playlist_status',
                'description',
                'include',
                'socials',
                'delivery_mans',
                'deposit_type',
                'supplied',
                'isShopify',
                'zones',
                'zone_id',
                'delivery_man_id',
                'staff_id',
                'from',
                'to',
                'from_date',
                'to_date',
                'staffs',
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
                'currentCreatorShift'
            ));
        }

        return view('admin.receiptSocials.index', compact(
            'countries',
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
            'financial_accounts',
            'product_type',
            'quickly',
            'playlist_status',
            'description',
            'include',
            'socials',
            'delivery_mans',
            'deposit_type',
            'supplied',
            'isShopify',
            'zones',
            'zone_id',
            'delivery_man_id',
            'staff_id',
            'from',
            'to',
            'from_date',
            'to_date',
            'staffs',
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
            'currentCreatorShift'
        ));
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
