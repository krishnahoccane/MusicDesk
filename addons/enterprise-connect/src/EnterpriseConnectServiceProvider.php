<?php

namespace LabelDesk\Addons\EnterpriseConnect;

use App\Models\QcEvent;
use App\Plugins\AddonServiceProvider;
use LabelDesk\Addons\EnterpriseConnect\Http\Middleware\AuthenticateNode;
use LabelDesk\Addons\EnterpriseConnect\Observers\QcEventObserver;
use LabelDesk\Addons\EnterpriseConnect\Livewire\ConnectToParent;
use LabelDesk\Addons\EnterpriseConnect\Livewire\EnterpriseAudit;
use LabelDesk\Addons\EnterpriseConnect\Livewire\EnterpriseOverview;
use LabelDesk\Addons\EnterpriseConnect\Livewire\EnterpriseWebhooks;
use LabelDesk\Addons\EnterpriseConnect\Livewire\ProfileCredentials;
use LabelDesk\Addons\EnterpriseConnect\Livewire\UserWhiteLabel;
use LabelDesk\Addons\EnterpriseConnect\Portal\EnterprisePortalClient;
use LabelDesk\Addons\EnterpriseConnect\Portal\EnterprisePortalContract;
use LabelDesk\Addons\EnterpriseConnect\Services\ProductionLock;
use LabelDesk\Addons\EnterpriseConnect\Services\RootHostDetector;
use LabelDesk\Addons\EnterpriseConnect\Services\Webhooks\WebhookDispatcher;
use LabelDesk\Addons\EnterpriseConnect\Support\NodeIdentity;
use Livewire\Livewire;

/**
 * Enterprise Connect — chain-based multi-tier label hierarchy.
 *
 * Label A (root host) ▶ B ▶ C ▶ D ▶ E, each child talking only to its immediate
 * parent. Releases, metadata, takedowns and Quality Control decisions propagate
 * up the chain to the root and approvals/rejections/reverts back down. Each
 * installation keeps its own database and release records; this add-on is the
 * orchestration and transport layer and REUSES the core release pipeline
 * (ReleaseService/TrackService), the v4.4.1 Quality Control engine
 * (QcWorkflowEngine) and the licensing/host-migration machinery — it never
 * duplicates them.
 *
 * Built phase by phase; see docs/ENTERPRISE_CONNECT_PROGRESS.md for what is
 * wired up so far. Only methods whose target classes exist are called here, so
 * the add-on always boots cleanly.
 */
class EnterpriseConnectServiceProvider extends AddonServiceProvider
{
    public const PERMISSIONS = [
        'enterprise.view' => 'View the enterprise hierarchy, connections and logs',
        'enterprise.manage' => 'Manage the enterprise connection, domains, allowance and QC config',
        'enterprise.approve' => 'Approve white-label and domain-authorization requests at the root host',
        'enterprise.credentials' => 'Issue and rotate Enterprise Connect API credentials',
    ];

    public function register(): void
    {
        $this->mergeConfigFrom($this->path('config/enterprise-connect.php'), 'enterprise-connect');

        $this->app->singleton(NodeIdentity::class);
        $this->app->bind(EnterprisePortalContract::class, EnterprisePortalClient::class);
        $this->app->singleton(RootHostDetector::class);
    }

    public function boot(): void
    {
        $this->app['router']->aliasMiddleware('node.auth', AuthenticateNode::class);

        $this->views();
        $this->migrations();
        $this->apiRoutes('routes/api.php');
        $this->webRoutes('routes/web.php');

        Livewire::component('enterprise-connect.connect', ConnectToParent::class);
        Livewire::component('enterprise-connect.profile-credentials', ProfileCredentials::class);
        Livewire::component('enterprise-connect.user-whitelabel', UserWhiteLabel::class);
        Livewire::component('enterprise-connect.overview', EnterpriseOverview::class);
        Livewire::component('enterprise-connect.webhooks', EnterpriseWebhooks::class);
        Livewire::component('enterprise-connect.audit', EnterpriseAudit::class);

        $this->permissions('enterprise_connect', 'Enterprise Connect', self::PERMISSIONS);

        // A detected-but-unconnected child blocks production writes (released on connect).
        $this->writeGuard(fn () => $this->app->make(ProductionLock::class)->reason());

        // Settings → Enterprise Connect (child connection) and the My Profile
        // credentials panel (via the core profile section hook).
        $this->settingsTab('settings.enterprise.connect', 'Enterprise Connect', 'link', 'enterprise.manage');
        $this->profileSection('enterprise-connect::profile-section');
        $this->userFormSection('enterprise-connect::user-whitelabel-section');

        // Multi-tier QC propagation: react to the core engine's immutable audit rows
        // (the engine fires no Laravel events) to forward up / cascade decisions down.
        QcEvent::observe(QcEventObserver::class);

        // Webhook delivery + retries, run by the core automatic-tasks loop (no cron).
        $this->backgroundTask('enterprise_webhooks', 1, fn () => $this->app->make(WebhookDispatcher::class)->runDue(), 'Enterprise webhook delivery');

        // Enterprise admin navigation section.
        $this->navigation('Enterprise', ['label' => 'Overview', 'icon' => 'network', 'route' => 'enterprise.overview', 'active' => 'enterprise.overview', 'permission' => 'enterprise.view']);
        $this->navigation('Enterprise', ['label' => 'Webhooks', 'icon' => 'webhook', 'route' => 'enterprise.webhooks', 'active' => 'enterprise.webhooks', 'permission' => 'enterprise.manage']);
        $this->navigation('Enterprise', ['label' => 'Audit log', 'icon' => 'scroll-text', 'route' => 'enterprise.audit', 'active' => 'enterprise.audit', 'permission' => 'enterprise.view']);
    }

    /** Enterprise records are kept on uninstall: they document what was exchanged across the chain. */
    public function uninstall(): void {}
}
