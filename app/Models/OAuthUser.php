<?php

namespace App\Models;

use App\Enums\UserRole;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * A row of the users table, seen by the OAuth guard ("api"). Claude as a connector signs in with OAuth
 * (laravel/mcp + Passport); agent tokens from `backoffice:agent` keep using Sanctum on User. Passport and
 * Sanctum both define createToken() with different signatures, so this is a separate small model on the same
 * table instead of a subclass of User. It only answers who someone is; it changes nothing.
 */
class OAuthUser extends Authenticatable implements OAuthenticatable
{
    use HasApiTokens;

    protected $table = 'users';

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return ['role' => UserRole::class, 'is_active' => 'boolean'];
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    /** The full User, for code that needs it (history, permissions). */
    public function user(): User
    {
        return User::findOrFail($this->getKey());
    }

    public function getMorphClass(): string
    {
        return (new User)->getMorphClass();
    }
}
