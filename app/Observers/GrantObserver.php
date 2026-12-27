<?php

namespace App\Observers;

use App\Models\Grant;
use App\Services\BrainFeed;
use App\Services\Webhooks;

/** Grants are what tokens read, so every change of access becomes an app webhook here (SPEC-provisioning E1), and an event for the organization's brain (BrainFeed). */
class GrantObserver
{
    public function saving(Grant $g): void
    {
        if (! $g->exists || $g->isDirty('app_role_id')) {
            $g->changed_at = now();
        }
    }

    public function created(Grant $g): void
    {
        Webhooks::grantChanged($g, 'granted');
        BrainFeed::grant($g, 'granted');
    }

    public function updated(Grant $g): void
    {
        if ($g->wasChanged('app_role_id')) {
            Webhooks::grantChanged($g, 'changed', (int) $g->getOriginal('app_role_id'));
            BrainFeed::grant($g, 'changed', (int) $g->getOriginal('app_role_id'));
        }
    }

    public function deleted(Grant $g): void
    {
        Webhooks::grantChanged($g, 'removed', (int) $g->app_role_id);
        BrainFeed::grant($g, 'removed', (int) $g->app_role_id);
    }
}
