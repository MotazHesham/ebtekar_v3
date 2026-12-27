<?php

namespace App\Observers;

use App\Models\User;
use App\Support\ReceiptSocialIndexCache;
use Illuminate\Database\Eloquent\Model;

class ReceiptSocialIndexCacheObserver
{
    public function saved(Model $model): void
    {
        if ($model instanceof User && !$model->wasRecentlyCreated && !$model->wasChanged(['name', 'user_type'])) {
            return;
        }

        ReceiptSocialIndexCache::forgetFor($model);
    }

    public function deleted(Model $model): void
    {
        ReceiptSocialIndexCache::forgetFor($model);
    }

    public function restored(Model $model): void
    {
        ReceiptSocialIndexCache::forgetFor($model);
    }

    public function forceDeleted(Model $model): void
    {
        ReceiptSocialIndexCache::forgetFor($model);
    }
}
