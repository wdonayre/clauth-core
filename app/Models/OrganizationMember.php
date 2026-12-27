<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * A row of organization_user (a person's membership of an organization). A model of its own only so attach, detach
 * and role changes fire events (App\Observers\OrganizationMemberObserver → CLBrain). Detach with no ids skips events:
 * pass the ids.
 */
class OrganizationMember extends Pivot
{
    protected $table = 'organization_user';
}
