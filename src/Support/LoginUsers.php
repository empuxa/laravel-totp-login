<?php

namespace Empuxa\TotpLogin\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class LoginUsers
{
    public static function query(Model $model): Builder
    {
        return method_exists($model, 'totpLoginScope')
            ? $model::totpLoginScope()
            : $model->newQuery();
    }
}
