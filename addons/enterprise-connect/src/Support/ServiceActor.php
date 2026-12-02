<?php

namespace LabelDesk\Addons\EnterpriseConnect\Support;

use App\Enums\SystemRole;
use App\Models\User;

/**
 * A dedicated, non-login service account used as the actor when mirroring a
 * release received from a child. It holds Super Admin so the core catalog
 * services (which gate on permissions and artist-account scope) accept the
 * write. The account is deactivated for interactive sign-in by having no usable
 * password; it exists only to attribute enterprise-created records.
 */
class ServiceActor
{
    public const EMAIL = 'enterprise-connect@system.local';

    public function user(): User
    {
        $user = User::query()->withTrashed()->firstOrNew(['email' => self::EMAIL]);

        if (! $user->exists) {
            $user->name = 'Enterprise Connect';
            $user->password = bin2hex(random_bytes(32)); // unusable; never used to sign in
            $user->is_active = true;
            $user->save();
        }

        if (! $user->hasRole(SystemRole::SuperAdmin->value)) {
            $user->assignRole(SystemRole::SuperAdmin->value);
        }

        return $user;
    }
}
