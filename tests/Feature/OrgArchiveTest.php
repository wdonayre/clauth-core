<?php

namespace Tests\Feature;

use App\Models\AppDomain;
use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\User;
use App\Services\Claims;
use App\Services\Domains;
use App\Services\TwoFactor;
use Illuminate\Support\Str;

/** Deleting an organization: first to the archive (restorable), then for good from there. */
class OrgArchiveTest extends ClauthTestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->makeUser('owner@clauth.test', ['name' => 'William', 'clauth_role' => 'owner']);
        $this->owner->forceFill(['two_factor_secret' => TwoFactor::newSecret(), 'two_factor_confirmed_at' => now()])->save();
    }

    private function as(User $u)
    {
        return $this->actingAs($u)->withSession(['auth.mfa' => true]);
    }

    public function test_archive_hides_the_organization_and_stops_its_access_until_restored(): void
    {
        $maria = $this->makeUser('maria@alabapparel.com');
        $maria->organizations()->attach($this->alab->id);
        $this->grant($maria, $this->alab, 'member');
        $grace = $this->makeUser('grace@cakesbygrace.ph');
        $grace->organizations()->attach([$this->cbg->id, $this->alab->id]);
        $this->grant($grace, $this->cbg, 'member');
        $this->grant($grace, $this->alab, 'member');
        $this->assertTrue(Claims::canUse($maria, $this->xp));

        $this->as($this->owner)->get('/admin/orgs/'.$this->alab->id.'/settings')->assertOk()->assertSee('Move to archive');
        $this->as($this->owner)->post('/admin/orgs/'.$this->alab->id.'/archive', ['confirm' => 'alab-apparel'])->assertRedirect(route('admin.orgs.archived'));

        $this->assertFalse(Claims::canUse($maria->fresh(), $this->xp->fresh()), 'no access through an archived organization');
        $this->assertTrue(Claims::canUse($grace->fresh(), $this->xp->fresh()), 'access through other organizations stays');
        $this->assertSame(['cakesbygrace'], array_keys(Claims::orgs($grace->fresh(), $this->xp->fresh())));
        $this->flushSession();
        $this->as($this->owner)->get('/admin/orgs')->assertOk()->assertDontSee('Alab Apparel')->assertSee('Archive');
        $this->as($this->owner)->get('/admin/orgs/'.$this->alab->id.'/settings')->assertNotFound();
        $this->as($this->owner)->get('/admin/archived-orgs')->assertOk()->assertSee('Alab Apparel')->assertSee('by William')->assertSee('Only when you delete it');
        $this->assertTrue(AuditEvent::where('event', 'org.archived')->exists());
        $this->as($this->owner)->get('/admin/audit')->assertOk()->assertSee('<b>Alab Apparel</b> to the archive', false);

        $this->as($this->owner)->post('/admin/archived-orgs/'.$this->alab->id.'/restore')->assertRedirect(route('admin.orgs.settings', $this->alab->id));
        $this->assertTrue(Claims::canUse($maria->fresh(), $this->xp->fresh()));
        $this->assertNull($this->alab->fresh()->archived_by);
    }

    public function test_archiving_a_publisher_stops_its_apps_and_its_sign_in_address(): void
    {
        $d = AppDomain::create(['host' => 'auth.cbg.test', 'organization_id' => $this->cbg->id, 'verify_token' => Str::lower(Str::random(32)), 'status' => 'active']);
        $d->apps()->attach($this->xp->id);
        $this->assertNotNull(Domains::activeFor('auth.cbg.test'));

        $this->as($this->owner)->get('/admin/orgs/'.$this->cbg->id.'/settings')->assertOk()->assertSee('stops signing anyone in, in every organization');
        $this->as($this->owner)->post('/admin/orgs/'.$this->cbg->id.'/archive', ['confirm' => 'cakesbygrace'])->assertSessionHasNoErrors();

        $this->assertTrue($this->xp->fresh()->isSuspended());
        $this->assertNull(Domains::activeFor('auth.cbg.test'));
        $this->get('/oauth/authorize?'.http_build_query(['client_id' => $this->client->id, 'redirect_uri' => self::REDIRECT, 'response_type' => 'code', 'scope' => 'openid', 'state' => 's', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256']))
            ->assertDontSee('Sign in to Xpenses');
    }

    public function test_delete_for_good_from_the_archive(): void
    {
        $only = $this->makeUser('only@cakesbygrace.ph');
        $only->organizations()->attach($this->cbg->id);
        $both = $this->makeUser('both@cakesbygrace.ph');
        $both->organizations()->attach([$this->cbg->id, $this->alab->id]);
        $this->as($this->owner)->post('/admin/orgs/'.$this->cbg->id.'/archive', ['confirm' => 'cakesbygrace']);

        // One of William's own businesses that still publishes Xpenses: hand it over first.
        $this->as($this->owner)->get('/admin/archived-orgs')->assertOk()->assertSee('still publishes Xpenses');
        $this->as($this->owner)->delete('/admin/archived-orgs/'.$this->cbg->id, ['confirm' => 'cakesbygrace'])->assertSessionHasErrors('confirm');
        $this->assertNotNull(Organization::withTrashed()->find($this->cbg->id));

        $this->xp->update(['owner_organization_id' => $this->alab->id]);
        $this->as($this->owner)->get('/admin/archived-orgs')->assertOk()->assertSee('1 account is deleted');
        $this->as($this->owner)->delete('/admin/archived-orgs/'.$this->cbg->id, ['confirm' => 'wrong'])->assertSessionHasErrors('confirm');
        $this->as($this->owner)->delete('/admin/archived-orgs/'.$this->cbg->id, ['confirm' => 'cakesbygrace'])->assertRedirect(route('admin.orgs.archived'));

        $this->assertNull(Organization::withTrashed()->find($this->cbg->id));
        $this->assertNull(User::withTrashed()->find($only->id));
        $this->assertNotNull(User::find($both->id));
        $this->assertNotNull($this->xp->fresh(), 'the app moved, so it stays');
        $this->assertTrue(AuditEvent::where('event', 'org.purged')->where('actor_user_id', $this->owner->id)->exists());
        // William's own businesses are never deleted automatically.
        $this->as($this->owner)->post('/admin/orgs/'.$this->alab->id.'/archive', ['confirm' => 'alab-apparel']);
        Organization::withTrashed()->find($this->alab->id)->forceFill(['deleted_at' => now()->subDays(90)])->save();
        $this->artisan('clauth:orgs-purge')->assertSuccessful();
        $this->assertNotNull(Organization::withTrashed()->find($this->alab->id));
    }

    public function test_the_archive_is_for_clauth_owners_only(): void
    {
        $olga = $this->makeUser('olga@alabapparel.com');
        $olga->organizations()->attach($this->alab->id, ['role' => 'owner']);
        $olga->forceFill(['two_factor_secret' => TwoFactor::newSecret(), 'two_factor_confirmed_at' => now()])->save();
        $this->as($this->owner)->post('/admin/orgs/'.$this->cbg->id.'/archive', ['confirm' => 'cakesbygrace']);
        $this->as($olga)->get('/admin/archived-orgs')->assertNotFound();
        $this->as($olga)->post('/admin/archived-orgs/'.$this->cbg->id.'/restore')->assertNotFound();
        $this->as($olga)->delete('/admin/archived-orgs/'.$this->cbg->id, ['confirm' => 'cakesbygrace'])->assertNotFound();
    }
}
