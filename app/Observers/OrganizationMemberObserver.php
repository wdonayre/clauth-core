<?php

namespace App\Observers;

use App\Models\OrganizationMember;
use App\Services\BrainFeed;

/** Joining, leaving and org-role changes reach the organization's brain (BrainFeed, when the organization is mapped). */
class OrganizationMemberObserver
{
    public function created(OrganizationMember $m): void
    {
        BrainFeed::member((string) $m->organization_id, (string) $m->user_id, 'joined', $m->role ?: 'member');
    }

    public function updated(OrganizationMember $m): void
    {
        if ($m->wasChanged('role')) {
            BrainFeed::member((string) $m->organization_id, (string) $m->user_id, 'role', $m->role, $m->getOriginal('role'));
        }
    }

    public function deleted(OrganizationMember $m): void
    {
        BrainFeed::member((string) $m->organization_id, (string) $m->user_id, 'left');
    }
}
