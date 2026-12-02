<?php

namespace App\Plugins;

/**
 * Extension points that running add-ons fill in. Core screens read them:
 * the sidebar (config "navigation"), the roles editor and seeder
 * (PermissionCatalog), the Settings tabs and the sign-in page.
 */
class PluginRegistry
{
    /** @var array<string, array{label: string, permissions: array<string, string>, plugin: string}> */
    public array $permissionGroups = [];

    /** @var list<array{route: string, label: string, icon: string, can: string, plugin: string}> */
    public array $settingsTabs = [];

    /** @var list<array{view: string, plugin: string}> */
    public array $loginButtons = [];

    /** @var list<array{view: string, plugin: string}> */
    public array $dashboardWidgets = [];

    /** @var list<array{view: string, plugin: string}> extra sections rendered on the user create/edit form (passed the subject $user) */
    public array $userFormSections = [];

    /** @var list<array{view: string, plugin: string}> extra sections rendered on the signed-in user's own profile page */
    public array $profileSections = [];

    /** @var array<string, array{minutes: int, run: callable, plugin: string, label: string}> background work, run without cron */
    public array $tasks = [];

    /** @var list<array{resolver: callable, plugin: string}> where to fetch a master that is not on the server any more */
    public array $fileSources = [];

    /** @var list<array{guard: callable, plugin: string}> extra reasons writes are blocked (e.g. an enterprise child not yet connected to its parent) */
    public array $writeGuards = [];

    /**
     * Add a sidebar item to a section (matched by its label, e.g. "Catalog",
     * "Business", "Administration"); a new section is created if needed.
     *
     * @param  array<string, mixed>  $item  same keys as config/navigation.php items
     */
    public function navigation(string $section, array $item, ?string $after = null): void
    {
        $nav = (array) config('navigation', []);
        $index = null;
        foreach ($nav as $i => $group) {
            if (($group['label'] ?? null) === $section) {
                $index = $i;
                break;
            }
        }
        if ($index === null) {
            $nav[] = ['label' => $section, 'items' => []];
            $index = array_key_last($nav);
        }

        $items = (array) ($nav[$index]['items'] ?? []);
        $position = count($items);
        if ($after !== null) {
            foreach ($items as $i => $existing) {
                if (($existing['route'] ?? null) === $after) {
                    $position = $i + 1;
                    break;
                }
            }
        }
        array_splice($items, $position, 0, [$item]);
        $nav[$index]['items'] = $items;

        config(['navigation' => $nav]);
    }

    /**
     * @param  array<string, string>  $permissions  name => label
     */
    public function permissions(string $key, string $label, array $permissions, string $plugin): void
    {
        $this->permissionGroups[$key] = ['label' => $label, 'permissions' => $permissions, 'plugin' => $plugin];
    }

    public function settingsTab(string $route, string $label, string $icon, string $can, string $plugin): void
    {
        $this->settingsTabs[] = compact('route', 'label', 'icon', 'can', 'plugin');
    }

    public function loginButton(string $view, string $plugin): void
    {
        $this->loginButtons[] = compact('view', 'plugin');
    }

    public function dashboardWidget(string $view, string $plugin): void
    {
        $this->dashboardWidgets[] = compact('view', 'plugin');
    }

    /**
     * A Blade view rendered as an extra full-width section on the user create/edit
     * screen (Administration → Users). The view receives `$user` (the subject
     * user, or null when creating). Add-ons enforce their own permissions and
     * persist their own data; core only renders the view.
     */
    public function userFormSection(string $view, string $plugin): void
    {
        $this->userFormSections[] = compact('view', 'plugin');
    }

    /**
     * A Blade view rendered as an extra section on the signed-in user's own
     * profile page (My Profile). The view receives `$user` (the current user).
     */
    public function profileSection(string $view, string $plugin): void
    {
        $this->profileSections[] = compact('view', 'plugin');
    }

    /**
     * Background work run by AutomaticTasks (after a response is sent, no cron needed)
     * every $minutes. $name must be unique, e.g. "media"; $label is shown on Administration → System.
     */
    public function task(string $name, int $minutes, callable $run, string $plugin, ?string $label = null): void
    {
        $this->tasks[$name] = ['minutes' => max(1, $minutes), 'run' => $run, 'plugin' => $plugin, 'label' => $label ?? $name];
    }

    /**
     * Asked when a track's master is not on the server (for example moved to cloud storage):
     * fn (Track $track, string $disposition, string $filename, string $asciiFilename): ?Response.
     * Return null when this add-on does not have the file.
     */
    public function fileSource(callable $resolver, string $plugin): void
    {
        $this->fileSources[] = compact('resolver', 'plugin');
    }

    /**
     * Register an extra condition under which data-changing requests are blocked,
     * on top of the license restricted mode. The guard is
     * `fn (): ?array{message: string, route?: string}` — return null to allow,
     * or a reason (and an optional route to redirect a non-JSON request to, e.g.
     * the enterprise connection page). Consulted by LicenseService::allowsWrites()
     * so both the route middleware and the EnforcesLicense trait honour it.
     */
    public function writeGuard(callable $guard, string $plugin): void
    {
        $this->writeGuards[] = compact('guard', 'plugin');
    }

    /** @return array{message: string, route?: string}|null the first guard that blocks writes */
    public function writeBlock(): ?array
    {
        foreach ($this->writeGuards as $entry) {
            $reason = ($entry['guard'])();
            if (is_array($reason) && ! empty($reason['message'])) {
                return $reason;
            }
        }

        return null;
    }

    /** @return list<string> */
    public function permissionNames(?string $plugin = null): array
    {
        return collect($this->permissionGroups)
            ->filter(fn ($g) => $plugin === null || $g['plugin'] === $plugin)
            ->flatMap(fn ($g) => array_keys($g['permissions']))->values()->all();
    }
}
