<?php

namespace App\Providers;

use App\Models\Admin\WorkDailyLog;
use App\Models\Admin\WorkDoc;
use App\Models\User\User;
use App\Models\Web\Comment;
use App\Observers\Admin\WorkDailyLogObserver;
use App\Observers\Admin\WorkDocObserver;
use App\Observers\UserObserver;
use App\Observers\Web\CommentObserver;
use App\Services\Api\Admin\ProductImage\Contracts\HostResolver;
use App\Services\Api\Admin\ProductImage\SystemHostResolver;
use App\Services\Api\Web\PublicStats\Providers\ChemnetToutiaoStatsProvider;
use App\Services\Api\Web\PublicStatsService;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(HostResolver::class, SystemHostResolver::class);
        $this->app->bind(PublicStatsService::class, function ($app) {
            return new PublicStatsService([
                $app->make(ChemnetToutiaoStatsProvider::class),
            ]);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Comment::observe(CommentObserver::class);
        User::observe(UserObserver::class);
        WorkDailyLog::observe(WorkDailyLogObserver::class);
        WorkDoc::observe(WorkDocObserver::class);
        JsonResource::withoutWrapping();
    }
}
