<?php
// Tạo migration mới: php artisan make:migration add_vnpay_fields_to_orders_table

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('payment_method')->default('cod')->after('status');
            $table->string('payment_status')->default('chưa thanh toán')->after('payment_method');
            $table->string('vnpay_txn_ref')->nullable()->after('payment_status');
            $table->string('vnpay_response_code')->nullable()->after('vnpay_txn_ref');
        });
    }

    public function down()
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['payment_method', 'payment_status', 'vnpay_txn_ref', 'vnpay_response_code']);
        });
    }
};