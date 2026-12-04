<?php

// Disposable demonstration fixtures. Never imports or modifies the working catalogue.
use App\Models\Product;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\RelatedProductsFixture;

require __DIR__.'/../../vendor/autoload.php';
try {
    $app = require __DIR__.'/../../bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    $connection = config('database.connections.mysql');
    if (! $app->environment('testing') || config('database.default') !== 'mysql'
        || $connection['host'] !== 'dvashop_related_mysql' || $connection['database'] !== 'dvashop_related_preview') {
        throw new RuntimeException('Preview is restricted to the disposable review database.');
    }
    config(['database.connections.review_admin' => array_replace($connection, ['database' => 'mysql'])]);
    DB::connection('review_admin')->statement('CREATE DATABASE IF NOT EXISTS dvashop_related_preview');
    if ($kernel->call('migrate', ['--force' => true]) !== 0) {
        throw new RuntimeException('Disposable preview migrations failed.');
    }
    if (! Product::where('slug', 'pr14-front-arch')->exists()) {
        DB::transaction(function (): void {
            RelatedProductsFixture::types();
            $scenario = RelatedProductsFixture::alfaScenario();
            $scenario['source']->update(['slug' => 'pr14-front-arch']);
            RelatedProductsFixture::product('arka/peredniaia', $scenario['alfa'], [
                'slug' => 'pr14-empty-arch', 'title' => 'Арка с неподтверждённым ограничением',
            ], 'Только специальный кузов');
            RelatedProductsFixture::product('arka/zadniaia', $scenario['alfa'], [
                'slug' => 'pr14-rear-arch', 'title' => 'Задняя арка Alfa Romeo 156 — проверка Барабана',
            ]);
        });
    }
    $source = Product::where('slug', 'pr14-front-arch')->firstOrFail();
    foreach ($source->fitments()->with('generation.model.make')->get() as $fitment) {
        echo 'PREVIEW '.$fitment->generation->model->make->title.' http://127.0.0.1:8094/products/pr14-front-arch?generation='.$fitment->vehicle_generation_id.PHP_EOL;
    }
    echo 'PREVIEW empty http://127.0.0.1:8094/products/pr14-empty-arch'.PHP_EOL;
    echo 'PREVIEW drum http://127.0.0.1:8094/products/pr14-rear-arch'.PHP_EOL;

} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(1);
}
