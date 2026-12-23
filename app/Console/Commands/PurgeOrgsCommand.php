<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\OrgLifecycle;
use Illuminate\Console\Command;

/** Daily: delete outside organizations archived more than 30 days ago (SPEC-organizations §10.5). William's own wait for a person. */
class PurgeOrgsCommand extends Command
{
    protected $signature = 'clauth:orgs-purge';

    protected $description = 'Delete for good outside organizations archived more than 30 days ago';

    public function handle(): int
    {
        foreach (Organization::onlyTrashed()->where('is_platform', false)
            ->where('deleted_at', '<', now()->subDays(OrgLifecycle::GRACE_DAYS))->get() as $org) {
            $this->line("purging {$org->slug}");
            OrgLifecycle::purge($org);
        }

        return self::SUCCESS;
    }
}
