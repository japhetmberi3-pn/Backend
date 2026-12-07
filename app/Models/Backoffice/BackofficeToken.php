<?php

namespace App\Models\Backoffice;

use Laravel\Sanctum\PersonalAccessToken;

/** Jetons de session du back-office, dans sa propre base. */
class BackofficeToken extends PersonalAccessToken
{
    protected $connection = 'backoffice';

    protected $table = 'personal_access_tokens';
}
