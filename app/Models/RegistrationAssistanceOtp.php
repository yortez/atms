<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $email
 * @property string $purpose
 * @property string $code_hash
 * @property string|null $verified_token_hash
 * @property int $attempts
 * @property Carbon $expires_at
 * @property Carbon|null $verified_at
 * @property Carbon|null $consumed_at
 * @property string|null $ip_address
 */
#[Fillable([
    'email',
    'purpose',
    'code_hash',
    'verified_token_hash',
    'attempts',
    'expires_at',
    'verified_at',
    'consumed_at',
    'ip_address',
])]
#[Hidden(['code_hash', 'verified_token_hash'])]
class RegistrationAssistanceOtp extends Model
{
    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'verified_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }
}

