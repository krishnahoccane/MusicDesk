<?php

namespace LabelDesk\Addons\EnterpriseConnect\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use LabelDesk\Addons\EnterpriseConnect\Mail\CredentialOtpMail;

/**
 * Email one-time codes for sensitive Enterprise Connect actions (issuing API
 * credentials). The code is emailed to the user and stored only as a hash with a
 * short TTL; a limited number of wrong attempts burns it. Codes are single-use.
 */
class OtpService
{
    public function issue(User $user, string $purpose): void
    {
        $length = (int) config('enterprise-connect.otp.length', 6);
        $code = str_pad((string) random_int(0, (10 ** $length) - 1), $length, '0', STR_PAD_LEFT);

        Cache::put($this->key($user, $purpose), [
            'hash' => Hash::make($code),
            'attempts' => 0,
        ], (int) config('enterprise-connect.otp.ttl', 600));

        Mail::to($user->email)->send(new CredentialOtpMail($code, $purpose));
    }

    public function verify(User $user, string $purpose, string $code): bool
    {
        $key = $this->key($user, $purpose);
        $entry = Cache::get($key);
        if (! is_array($entry)) {
            return false;
        }

        if (($entry['attempts'] ?? 0) >= (int) config('enterprise-connect.otp.max_attempts', 5)) {
            Cache::forget($key);

            return false;
        }

        if (Hash::check($code, $entry['hash'])) {
            Cache::forget($key); // single use

            return true;
        }

        $entry['attempts'] = ($entry['attempts'] ?? 0) + 1;
        Cache::put($key, $entry, (int) config('enterprise-connect.otp.ttl', 600));

        return false;
    }

    public function pending(User $user, string $purpose): bool
    {
        return Cache::has($this->key($user, $purpose));
    }

    protected function key(User $user, string $purpose): string
    {
        return 'enterprise:otp:'.$purpose.':'.$user->id;
    }
}
