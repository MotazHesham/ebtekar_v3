<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $indexes = [
            'receipt_socials_list_sort_index' => ['quickly', 'quickly_return', 'client_review', 'created_at'],
            'receipt_socials_playlist_status_index' => ['playlist_status'],
            'receipt_socials_staff_id_index' => ['staff_id'],
            'receipt_socials_delivery_man_id_index' => ['delivery_man_id'],
            'receipt_socials_shipping_country_id_index' => ['shipping_country_id'],
            'receipt_socials_created_at_index' => ['created_at'],
            'receipt_socials_order_num_index' => ['order_num'],
            'receipt_socials_phone_number_index' => ['phone_number'],
            'receipt_socials_send_to_delivery_date_index' => ['send_to_delivery_date'],
            'receipt_socials_shopify_order_num_index' => ['shopify_order_num'],
            'receipt_socials_delivery_status_index' => ['delivery_status'],
            'receipt_socials_payment_status_index' => ['payment_status'],
            'receipt_socials_deleted_created_index' => ['deleted_at', 'created_at'],
            'receipt_socials_quickly_return_index' => ['quickly_return'],
        ];

        foreach ($indexes as $indexName => $columns) {
            if ($this->indexExists('receipt_socials', $indexName)) {
                continue;
            }

            foreach ($columns as $column) {
                if (!Schema::hasColumn('receipt_socials', $column)) {
                    continue 2;
                }
            }

            Schema::table('receipt_socials', function (Blueprint $table) use ($indexName, $columns) {
                $table->index($columns, $indexName);
            });
        }
    }

    public function down(): void
    {
        $indexNames = [
            'receipt_socials_list_sort_index',
            'receipt_socials_playlist_status_index',
            'receipt_socials_staff_id_index',
            'receipt_socials_delivery_man_id_index',
            'receipt_socials_shipping_country_id_index',
            'receipt_socials_created_at_index',
            'receipt_socials_order_num_index',
            'receipt_socials_phone_number_index',
            'receipt_socials_send_to_delivery_date_index',
            'receipt_socials_shopify_order_num_index',
            'receipt_socials_delivery_status_index',
            'receipt_socials_payment_status_index',
            'receipt_socials_deleted_created_index',
            'receipt_socials_quickly_return_index',
        ];

        foreach ($indexNames as $indexName) {
            if (!$this->indexExists('receipt_socials', $indexName)) {
                continue;
            }

            Schema::table('receipt_socials', function (Blueprint $table) use ($indexName) {
                $table->dropIndex($indexName);
            });
        }
    }

    private function indexExists(string $table, string $indexName): bool
    {
        $database = DB::getDatabaseName();

        return DB::table('information_schema.statistics')
            ->where('table_schema', $database)
            ->where('table_name', $table)
            ->where('index_name', $indexName)
            ->exists();
    }
};
