<?php

namespace LabelDesk\Addons\EnterpriseConnect\Observers;

use App\Models\QcEvent;
use LabelDesk\Addons\EnterpriseConnect\Services\Qc\QcPropagator;

/**
 * Bridges the core QC engine to enterprise propagation. The engine fires no
 * Laravel events; it writes immutable {@see QcEvent} audit rows. We observe those
 * rows and let {@see QcPropagator} decide whether to forward up or cascade down.
 * The propagator is resolved lazily so this observer adds nothing to boot.
 */
class QcEventObserver
{
    public function created(QcEvent $event): void
    {
        app(QcPropagator::class)->onQcEvent($event);
    }
}
