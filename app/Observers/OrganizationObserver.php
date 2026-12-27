<?php

namespace App\Observers;

use App\Models\Organization;
use App\Services\BrainFeed;

/** An organization being created, archived or restored reaches its brain (BrainFeed, when it is mapped). */
class OrganizationObserver
{
    public function created(Organization $org): void
    {
        BrainFeed::org($org, 'created');
    }

    public function deleted(Organization $org): void
    {
        if (! $org->isForceDeleting()) {
            BrainFeed::org($org, 'archived');
        }
    }

    public function restored(Organization $org): void
    {
        BrainFeed::org($org, 'restored');
    }
}
