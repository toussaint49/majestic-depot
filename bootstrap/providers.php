<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\Filament\GerantPanelProvider;

return [
    AppServiceProvider::class,
    AdminPanelProvider::class,
    GerantPanelProvider::class,
];
