<?php

namespace App\Modules\Identity\Infrastructure\Auth;

use Illuminate\Auth\EloquentUserProvider;

/** Do not restore a revoked physical identity from a session or remember cookie. */
final class IdentityUserProvider extends EloquentUserProvider
{
    protected function newModelQuery($model = null)
    {
        return parent::newModelQuery($model)->whereNull('identity_authentication_revoked_at');
    }
}
