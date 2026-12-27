<?php

namespace App\Providers;

use App\Models\User;
use ElgiborSolution\Attachments\Models\Attachment;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // laravel-attachments denies every download until this Gate exists. The package already answers 404 for
        // another tenant's file; the tenant check is repeated so the Gate stays safe wherever it is reused.
        // Allowed: the uploader, or whoever your policy lets `view` the record the file belongs to
        // (add a policy per attachable model; without one only the uploader gets the file).
        Gate::define('attachments.view', function (User $user, Attachment $attachment): bool {
            $tenants = app(TenantResolver::class);
            $tenant = $attachment->tenant_id;
            // A tenant's file: the user's own tenant (or one `elgibor.tenant-access` allows). No-tenant file: central users only.
            if ($tenant === null ? $tenants->forUser($user) !== null : ! $tenants->allows($user, $tenant)) {
                return false;
            }

            return $attachment->uploaded_by === (string) $user->getKey()
                || ($attachment->attachable !== null && $user->can('view', $attachment->attachable));
        });
    }
}
