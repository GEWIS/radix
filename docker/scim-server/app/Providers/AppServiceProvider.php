<?php

namespace App\Providers;

use App\SCIM\CustomSCIMConfig;
use ArieTimmerman\Laravel\SCIMServer\SCIMConfig as BaseSCIMConfig;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(BaseSCIMConfig::class, CustomSCIMConfig::class);
    }

    public function boot(): void
    {
        // Flat resources, as Authentik returns them, and the page size the sync client falls back to.
        config([
            'scim.omit_main_schema_in_return' => true,
            'scim.omit_null_values' => true,
            'scim.pagination.defaultPageSize' => 20,
            'scim.pagination.maxPageSize' => 100,
        ]);
    }
}
