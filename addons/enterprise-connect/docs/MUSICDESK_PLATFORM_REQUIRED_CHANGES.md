# MusicDesk Platform — Required Core Changes for Enterprise Connect

This records the changes Enterprise Connect needs in the **core app** (`E:\Claude Applications\MusicDesk`),
as opposed to the add-on itself (which is self-contained) or the licensing portal (see
`MUSICDESK_LICENSING_PORTAL_UPDATES.md`). Changes marked **APPLIED** are implemented in this repo by
the Enterprise Connect work; they are small, generic extension points other add-ons can reuse.

Nothing here is customer-specific and none of it hard-codes Enterprise Connect into core.

---

## 1. Plugin section hooks on the user form and profile (APPLIED)

**Why:** the white-label toggles must appear on the existing `/users/{id}/edit` page and the
Enterprise Connect credentials panel on `/profile`. Both are core Livewire components
(`App\Livewire\Users\Form`, `App\Livewire\Profile\Edit`) with no extension point.

**What was added** (generic `PluginRegistry` section hooks, mirroring the existing
`loginButtons`/`dashboardWidgets` pattern):

- `app/Plugins/PluginRegistry.php`
  - `public array $userFormSections` / `public array $profileSections`.
  - `userFormSection(string $view, string $plugin)` / `profileSection(string $view, string $plugin)`.
- `app/Plugins/AddonServiceProvider.php`
  - `protected function userFormSection(string $view)` / `protected function profileSection(string $view)`.
- `resources/views/livewire/users/form.blade.php` — after the form row, when editing:
  ```blade
  @if ($editing)
      @foreach (app(\App\Plugins\PluginRegistry::class)->userFormSections as $section)
          @include($section['view'], ['user' => $user])
      @endforeach
  @endif
  ```
- `resources/views/livewire/profile/edit.blade.php` — before the closing `@script`:
  ```blade
  @foreach (app(\App\Plugins\PluginRegistry::class)->profileSections as $section)
      @include($section['view'], ['user' => $user])
  @endforeach
  ```

**Contract:** the view is an add-on Blade view (`<slug>::...`) and receives `$user`. The add-on
renders its own Livewire component inside and enforces its own permissions; core only renders the
view. No behaviour changes when no add-on registers a section.

---

## 2. Write-guard hook for the unconnected-child production lock (APPLIED)

**Why:** a child installation must block production writes until it is connected to its parent —
the same user experience as the license restricted mode, but for a different reason.

**What was added:**

- `app/Plugins/PluginRegistry.php`
  - `public array $writeGuards` + `writeGuard(callable $guard, string $plugin)`.
  - `writeBlock(): ?array{message,route?}` — runs the guards, returns the first block.
- `app/Plugins/AddonServiceProvider.php`
  - `protected function writeGuard(callable $guard)`.
- `app/Services/License/LicenseService.php`
  - `allowsWrites()` now returns `snapshot()->allowsWrites() && writeBlock() === null`.
  - new `writeBlock(): ?array` resolves `PluginRegistry` (only if bound) and returns its block.
- `app/Http/Middleware/LicenseMiddleware.php`
  - the write check now uses `$this->license->allowsWrites()` (so add-on guards apply at the route
    level too) and, when the block comes from an add-on (not the license), redirects to the guard's
    route (falling back to `license.show` if that route is not registered) with the guard's message.

**Contract:** a guard is `fn (): ?array{message: string, route?: string}` — null to allow. Because
both `LicenseMiddleware` and the `App\Livewire\Concerns\EnforcesLicense` trait route through
`LicenseService::allowsWrites()`, one guard covers both route-level POSTs and Livewire write
actions. The add-on's own connection component does its own checks and does not call the trait, so
"Connect to Parent" is never blocked by the lock it is meant to release. No behaviour changes when
no guard is registered.

---

## 3. Optional (NOT required for v1) — release-page action hook

A hook to render an add-on action/badge on the core release page (`App\Livewire\Releases\Show`)
would let Enterprise Connect surface upstream QC/sync status inline. v1 works without it (the add-on
has its own Enterprise pages). If added later, mirror the section-hook pattern above
(`releasePageSections`, passed the `$release`).

---

## 4. Things Enterprise Connect does NOT need from core

- **No change to `QcWorkflowEngine`.** It is resolved and called as-is; reactive propagation hooks
  via an Eloquent observer on the immutable `QcEvent` row (no core event bus needed).
- **No change to `ReleaseService`/`TrackService`.** ISRC/UPC are already external-supply-and-preserve.
- **No change to the media layer.** The existing `fileSource()` hook serves off-server masters.

---

## Verification

Core suites run clean against these changes: `php vendor/bin/phpunit --testsuite Licensing` →
76 tests, with only one **pre-existing, date-sensitive** failure (`FreeTrialTest::
test_an_ended_trial_is_read_only_then_locked_with_a_buy_link`) that also fails on the untouched
tree. The add-on suite (`php vendor/bin/phpunit addons/enterprise-connect`) exercises the hooks.
