<?php

namespace LabelDesk\Addons\EnterpriseConnect\Livewire;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseCredential;
use LabelDesk\Addons\EnterpriseConnect\Services\CredentialService;
use LabelDesk\Addons\EnterpriseConnect\Services\OtpService;
use Livewire\Attributes\Validate;
use Livewire\Component;

/**
 * My Profile → Enterprise Connect Credentials. Issuing a credential is guarded by
 * a re-check of the account password and an email one-time code, and the client
 * secret is shown exactly once. Rotation invalidates the previous secret
 * immediately; revocation disables the credential.
 *
 * Rendered as a profile section (PluginRegistry::profileSection) and shown only
 * to users who hold the enterprise.credentials permission.
 */
class ProfileCredentials extends Component
{
    public const PURPOSE = 'credentials';

    /** password | otp | done */
    public string $step = 'password';

    #[Validate('required|string')]
    public string $password = '';

    #[Validate('required|string')]
    public string $code = '';

    #[Validate('required|string')]
    public string $authorized_domain = '';

    public ?string $label = null;

    /** Shown exactly once after issuing. */
    public ?string $issuedClientId = null;

    public ?string $issuedSecret = null;

    public ?string $issuedHmac = null;

    public function startOtp(OtpService $otp): void
    {
        $this->authorize('enterprise.credentials');
        $this->validateOnly('password');

        $key = 'ec-cred-otp:'.auth()->id();
        if (RateLimiter::tooManyAttempts($key, (int) config('enterprise-connect.throttle.auth_per_minute', 10))) {
            $this->addError('password', __('Too many attempts. Please wait a minute and try again.'));

            return;
        }
        RateLimiter::hit($key, 60);

        if (! Hash::check($this->password, (string) auth()->user()->password)) {
            $this->addError('password', __('That password is incorrect.'));

            return;
        }

        $otp->issue(auth()->user(), self::PURPOSE);
        $this->reset('password');
        $this->step = 'otp';
    }

    public function issue(OtpService $otp, CredentialService $credentials): void
    {
        $this->authorize('enterprise.credentials');
        $this->validate(['code' => 'required|string', 'authorized_domain' => 'required|string|min:3']);

        if (! $otp->verify(auth()->user(), self::PURPOSE, trim($this->code))) {
            $this->addError('code', __('That code is incorrect or has expired.'));

            return;
        }

        $result = $credentials->issue(auth()->user(), $this->authorized_domain, $this->label ?: null);

        $this->issuedClientId = $result['client_id'];
        $this->issuedSecret = $result['client_secret'];
        $this->issuedHmac = $result['hmac_secret'];
        $this->reset('code', 'authorized_domain', 'label');
        $this->step = 'done';
    }

    public function rotate(CredentialService $credentials, int $id): void
    {
        $this->authorize('enterprise.credentials');
        $credential = $this->ownedCredential($id);

        $result = $credentials->rotate($credential);
        $this->issuedClientId = $credential->client_id;
        $this->issuedSecret = $result['client_secret'];
        $this->issuedHmac = null;
        $this->step = 'done';
    }

    public function revoke(CredentialService $credentials, int $id): void
    {
        $this->authorize('enterprise.credentials');
        $credentials->revoke($this->ownedCredential($id));
    }

    public function reset_flow(): void
    {
        $this->reset('step', 'password', 'code', 'authorized_domain', 'label', 'issuedClientId', 'issuedSecret', 'issuedHmac');
        $this->step = 'password';
    }

    protected function ownedCredential(int $id): EnterpriseCredential
    {
        return EnterpriseCredential::query()->where('user_id', auth()->id())->findOrFail($id);
    }

    public function render(): View
    {
        return view('enterprise-connect::profile-credentials', [
            'credentials' => EnterpriseCredential::query()->where('user_id', auth()->id())->latest()->get(),
        ]);
    }
}
