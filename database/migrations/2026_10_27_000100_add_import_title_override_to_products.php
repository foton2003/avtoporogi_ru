<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->string('import_title_override', 250)->nullable();
            $table->decimal('import_price_override', 12, 2)->nullable();
        });
        Schema::table('product_variants', fn (Blueprint $table) => $table->decimal('import_price_override', 12, 2)->nullable());
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['import_title_override', 'import_price_override']);
        });
        Schema::table('product_variants', fn (Blueprint $table) => $table->dropColumn('import_price_override'));
    }
};
