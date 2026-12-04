<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->json('marketing_attribution')->nullable();
        });
        Schema::table('storefront_inquiries', function (Blueprint $table): void {
            $table->json('marketing_attribution')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('storefront_inquiries', function (Blueprint $table): void {
            $table->dropColumn('marketing_attribution');
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('marketing_attribution');
        });
    }
};
