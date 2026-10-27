<?php

namespace Workbench\App\Resolvers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use RingleSoft\LaravelProcessApproval\Contracts\UserResolver;

class FixedUserResolver implements UserResolver
{
    public static Authenticatable|null $user = null;

    public function resolve(Request|null $request = null): Authenticatable|null
    {
        return static::$user;
    }
}
