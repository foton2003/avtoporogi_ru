<?php

namespace App\Providers;

use App\Models\ImportRun;
use App\Models\ProductFitment;
use App\Models\ProductOptionGroup;
use App\Models\ProductOptionValue;
use App\Models\ProductVariant;
use App\Models\VehicleGeneration;
use App\Models\VehicleMake;
use App\Models\VehicleModel;
use App\Observers\CatalogSearchDependencyObserver;
use App\Observers\CatalogSearchImportObserver;
use App\Services\Catalog\CatalogConfigurations;
use App\Services\Catalog\CatalogImportContext;
use App\Services\Catalog\CatalogPricingSchema;
use App\Services\Feeds\YandexFeedInvalidator;
use App\Services\Import\CatalogImportIdentity;
use App\Services\Import\CatalogImportStartPreparation;
use App\Services\Import\CatalogImportTypeSchema;
use App\Services\ImportLogger;
use App\Services\ImportRunStats;
use App\Services\SpreadsheetReader;
use App\Services\Storefront\AboutPageViewDataProvider;
use App\Services\Storefront\FaqPageViewDataProvider;
use App\Services\Storefront\GlobalStorefrontDataProvider;
use App\Services\Storefront\HomepageViewDataProvider;
use App\Services\Storefront\HowPageViewDataProvider;
use App\Services\Storefront\PartnersPageViewDataProvider;
use App\Services\Storefront\PaymentPageViewDataProvider;
use App\ViewData\Storefront\AboutPageViewData;
use App\ViewData\Storefront\FaqPageViewData;
use App\ViewData\Storefront\GlobalStorefrontData;
use App\ViewData\Storefront\HomepageViewData;
use App\ViewData\Storefront\HowPageViewData;
use App\ViewData\Storefront\PartnersPageViewData;
use App\ViewData\Storefront\PaymentPageViewData;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(ImportRunStats::class);
        $this->app->scoped(ImportLogger::class);
        $this->app->scoped(CatalogImportTypeSchema::class);
        $this->app->scoped(CatalogImportIdentity::class);
        $this->app->scoped(SpreadsheetReader::class);
        $this->app->scoped(CatalogImportStartPreparation::class);
        $this->app->scoped(CatalogPricingSchema::class);
        $this->app->scoped(CatalogConfigurations::class);
        $this->app->scoped(
            GlobalStorefrontData::class,
            fn (Application $app): GlobalStorefrontData => $app->make(GlobalStorefrontDataProvider::class)->load(),
        );
        $this->app->bind(
            HomepageViewData::class,
            fn (Application $app): HomepageViewData => $app->make(HomepageViewDataProvider::class)->load(),
        );
        $this->app->bind(
            AboutPageViewData::class,
            fn (Application $app): AboutPageViewData => $app->make(AboutPageViewDataProvider::class)->load(),
        );
        $this->app->bind(
            HowPageViewData::class,
            fn (Application $app): HowPageViewData => $app->make(HowPageViewDataProvider::class)->load(),
        );
        $this->app->bind(
            PaymentPageViewData::class,
            fn (Application $app): PaymentPageViewData => $app->make(PaymentPageViewDataProvider::class)->load(),
        );
        $this->app->bind(
            FaqPageViewData::class,
            fn (Application $app): FaqPageViewData => $app->make(FaqPageViewDataProvider::class)->load(),
        );
        $this->app->bind(
            PartnersPageViewData::class,
            fn (Application $app): PartnersPageViewData => $app->make(PartnersPageViewDataProvider::class)->load(),
        );
    }

    public function boot(): void
    {
        Event::listen(ConnectionEstablished::class,
            fn ($event) => CatalogImportContext::register($event->connection));
        foreach ([VehicleMake::class, VehicleModel::class, VehicleGeneration::class, ProductVariant::class, ProductFitment::class, ProductOptionValue::class, ProductOptionGroup::class] as $model) {
            $model::observe(CatalogSearchDependencyObserver::class);
        }
        ImportRun::observe(CatalogSearchImportObserver::class);
        DB::listen(function (QueryExecuted $event): void {
            if (preg_match('/^\s*(?:create|alter|drop|rename|attach|detach)\b/i', $event->sql)) {
                app(CatalogPricingSchema::class)->forget($event->connection);
            }
            app(YandexFeedInvalidator::class)->queryExecuted($event);
        });
    }
}
