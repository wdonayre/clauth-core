<?php

namespace Tests\Feature;

use App\Models\Grant;
use App\Models\User;
use App\Services\BrainFeed;
use App\Services\Installations;
use App\Services\OrgLifecycle;
use App\Services\TwoFactor;
use Illuminate\Support\Facades\DB;

/** CLBrain connector: business events per organization brain (config/clbrain.php, App\Services\BrainFeed). */
class ClbrainConnectorTest extends ClauthTestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->makeUser('william@thecakelabs.com', ['name' => 'William', 'clauth_role' => 'owner']);
        $this->owner->forceFill(['two_factor_secret' => TwoFactor::newSecret(), 'two_factor_confirmed_at' => now()])->save();
        $this->connect();
    }

    protected function tearDown(): void
    {
        BrainFeed::useTransport(null);
        parent::tearDown();
    }

    /** CakesbyGrace → brain cakes-by-grace; Alab Apparel unmapped unless $alab. */
    private function connect(string $url = 'http://brain.test/v1/orgs/{brain}/events', bool $alab = false): void
    {
        config([
            'clbrain.url_template' => $url,
            'clbrain.orgs' => [$this->cbg->id => 'cakes-by-grace'] + ($alab ? [$this->alab->id => 'alab-apparel'] : []),
            'clbrain.secrets' => ['cakes-by-grace' => 'cbg-secret', 'alab-apparel' => 'alab-secret'],
        ]);
        BrainFeed::forget();
    }

    private function as(User $u)
    {
        return $this->actingAs($u)->withSession(['auth.mfa' => true]);
    }

    private function rows(): \Illuminate\Support\Collection
    {
        return DB::table('clbrain_outbox')->orderBy('id')->get()->map(fn ($r) => (array) $r + ['event' => json_decode($r->body, true)]);
    }

    private function clear(): void
    {
        DB::table('clbrain_outbox')->delete();
    }

    public function test_role_change_in_a_mapped_org_writes_one_row(): void
    {
        $maria = $this->makeUser();
        $this->grant($maria, $this->cbg, 'member');
        $this->clear();

        $this->as($this->owner)->post("/admin/users/{$maria->id}/grants", ['organization_id' => $this->cbg->id,
            'roles' => [$this->xp->id => (string) $this->role('finance')->id]])->assertRedirect();

        $this->assertSame('finance', Grant::with('role')->where('user_id', $maria->id)->first()->role->key);
        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame('cakes-by-grace', $row['brain']);
        $this->assertSame('pending', $row['status']);
        $e = $row['event'];
        $this->assertSame('clauth', $e['source']);
        $this->assertSame('William changed Maria Santos\'s role in Xpenses at CakesbyGrace from Member to Finance.', $e['text']);
        $this->assertSame('clauth:user/'.$maria->sub(), $e['thread']);
        $this->assertSame(['name' => 'William', 'role' => 'staff', 'id' => 'clauth:user/'.$this->owner->sub()], $e['author']);
        $this->assertEqualsCanonicalizing(['clauth:user/'.$maria->sub(), 'clauth:app/'.$this->xp->id, 'clauth:org/'.$this->cbg->id], $e['refs']);
        $this->assertStringStartsWith('org/'.$this->cbg->id.'/access/'.$maria->id.'/'.$this->xp->id.'/', $e['external_id']);
    }

    public function test_unmapped_org_writes_nothing(): void
    {
        $ana = $this->makeUser('ana@alabapparel.com', ['name' => 'Ana']);
        $g = $this->grant($ana, $this->alab, 'member');
        $g->update(['app_role_id' => $this->role('finance')->id]);
        $g->delete();
        $ana->organizations()->detach([$this->alab->id]);
        Installations::remove($this->xp, $this->alab);
        $this->assertSame(0, DB::table('clbrain_outbox')->count());
    }

    public function test_connector_off_writes_nothing(): void
    {
        $this->connect('');
        $maria = $this->makeUser();
        $g = $this->grant($maria, $this->cbg, 'member');
        $g->update(['app_role_id' => $this->role('finance')->id]);
        $maria->organizations()->updateExistingPivot($this->cbg->id, ['role' => 'admin']);
        $maria->organizations()->detach([$this->cbg->id]);
        OrgLifecycle::archive($this->cbg, $this->owner);
        $this->assertSame(0, DB::table('clbrain_outbox')->count());

        $this->artisan('clbrain:orgs send')->expectsOutputToContain('connector is off')->assertExitCode(0);
    }

    public function test_rolled_back_change_writes_nothing(): void
    {
        $maria = $this->makeUser();
        $g = $this->grant($maria, $this->cbg, 'member');
        $this->clear();
        try {
            DB::transaction(function () use ($g) {
                $g->update(['app_role_id' => $this->role('finance')->id]);
                $this->assertSame(1, DB::table('clbrain_outbox')->count());
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, DB::table('clbrain_outbox')->count());
    }

    public function test_each_business_event_in_plain_words(): void
    {
        $maria = $this->makeUser();
        $this->actingAs($this->owner);
        $maria->organizations()->attach($this->cbg->id, ['joined_at' => now(), 'role' => 'member']);
        $g = Grant::create(['user_id' => $maria->id, 'app_id' => $this->xp->id, 'organization_id' => $this->cbg->id, 'app_role_id' => $this->role('member')->id]);
        $g->update(['app_role_id' => $this->role('finance')->id]);
        $maria->organizations()->updateExistingPivot($this->cbg->id, ['role' => 'admin']);
        $g->delete();
        $maria->organizations()->detach([$this->cbg->id]);
        Installations::remove($this->xp, $this->cbg);
        Installations::add($this->xp, $this->cbg, $this->owner);
        OrgLifecycle::archive($this->cbg, $this->owner);
        OrgLifecycle::restore($this->cbg);

        $this->assertSame([
            'William added Maria Santos to CakesbyGrace as member.',
            'William gave Maria Santos the Member role in Xpenses at CakesbyGrace.',
            'William changed Maria Santos\'s role in Xpenses at CakesbyGrace from Member to Finance.',
            'William changed Maria Santos\'s role in CakesbyGrace from member to admin.',
            'William removed Maria Santos\'s access to Xpenses at CakesbyGrace (was Finance).',
            'William removed Maria Santos from CakesbyGrace.',
            'William disconnected Xpenses from CakesbyGrace: nobody there can sign in to it now.',
            'William connected Xpenses to CakesbyGrace: its people can now be given access to it.',
            'William moved CakesbyGrace to the archive in Clauth: its apps stop signing people in until it is restored.',
            'William restored CakesbyGrace from the archive in Clauth.',
        ], $this->rows()->pluck('event.text')->all());
        $this->assertSame(['cakes-by-grace'], $this->rows()->pluck('brain')->unique()->values()->all());
    }

    public function test_no_secret_fields_in_any_payload(): void
    {
        $maria = $this->makeUser('maria@cakesbygrace.ph', ['phone' => '+639171234567']);
        $maria->forceFill(['two_factor_secret' => TwoFactor::newSecret(), 'two_factor_confirmed_at' => now()])->save();
        // A sign-in, a failed sign-in and a password change are not business events: they write nothing.
        $this->post('/login', ['email' => $maria->email, 'password' => 'wrong password'])->assertRedirect();
        $this->assertSame(0, DB::table('clbrain_outbox')->count());

        $this->actingAs($this->owner);
        $maria->organizations()->attach($this->cbg->id, ['joined_at' => now(), 'role' => 'member', 'external_id' => 'hr-0042']);
        $g = Grant::create(['user_id' => $maria->id, 'app_id' => $this->xp->id, 'organization_id' => $this->cbg->id, 'app_role_id' => $this->role('member')->id]);
        $g->update(['app_role_id' => $this->role('finance')->id]);
        $g->delete();
        $maria->organizations()->detach([$this->cbg->id]);
        Installations::remove($this->xp, $this->cbg);
        OrgLifecycle::archive($this->cbg, $this->owner);

        $rows = $this->rows();
        $this->assertGreaterThanOrEqual(6, $rows->count());
        $secrets = [self::PASSWORD, 'wrong password', $maria->email, $this->owner->email, '+639171234567', $maria->two_factor_secret,
            $this->owner->two_factor_secret, $this->secret, 'cbg-secret', '127.0.0.1', 'hr-0042', (string) $maria->getAuthPassword()];
        foreach ($rows as $row) {
            $e = $row['event'];
            $this->assertSame([], array_diff(array_keys($e), ['source', 'external_id', 'time', 'text', 'thread', 'author', 'refs']), $row['body']);
            $this->assertSame([], array_diff(array_keys($e['author']), ['name', 'role', 'id']));
            foreach ($secrets as $s) {
                $this->assertStringNotContainsString($s, $row['body']);
            }
            $this->assertDoesNotMatchRegularExpression('/password|token|secret|\bcode\b|\bip\b|e-?mail/i', $row['body']);
        }
    }

    public function test_send_posts_each_brain_to_its_own_url_signed_with_its_own_secret(): void
    {
        $this->connect(alab: true);
        $posts = [];
        BrainFeed::useTransport(function (string $url, array $headers, string $body) use (&$posts) {
            $posts[] = compact('url', 'headers', 'body');

            return [201, '{"status":"saved"}'];
        });
        $maria = $this->makeUser();
        $ana = $this->makeUser('ana@alabapparel.com', ['name' => 'Ana']);
        $this->grant($maria, $this->cbg, 'member');
        $this->grant($ana, $this->alab, 'finance');
        $this->assertSame(['alab-apparel', 'cakes-by-grace'], $this->rows()->pluck('brain')->unique()->sort()->values()->all());

        $this->artisan('clbrain:orgs send')->assertExitCode(0);

        $this->assertSame(0, DB::table('clbrain_outbox')->where('status', '!=', 'sent')->count());
        // 0.3.0 heartbeats (at most one per brain every 15 min; a stamp file in the temp folder) go to /heartbeat.
        $beats = array_filter($posts, fn ($p) => str_ends_with($p['url'], '/heartbeat'));
        foreach ($beats as $p) {
            $this->assertMatchesRegularExpression('#^http://brain\.test/v1/orgs/(cakes-by-grace|alab-apparel)/heartbeat$#', $p['url']);
            $this->assertSame(['package' => 'clbrain/laravel', 'version' => '0.3.0'], array_intersect_key(json_decode($p['body'], true), ['package' => 1, 'version' => 1]));
        }
        $posts = array_values(array_filter($posts, fn ($p) => str_ends_with($p['url'], '/events')));
        $this->assertCount($this->rows()->count(), $posts);
        foreach ($posts as $p) {
            $e = json_decode($p['body'], true);
            $brain = str_contains($e['text'], 'Alab Apparel') ? 'alab-apparel' : 'cakes-by-grace';
            $this->assertSame("http://brain.test/v1/orgs/{$brain}/events", $p['url']);
            preg_match('/X-CLBrain-Timestamp: (\d+)/', implode("\n", $p['headers']), $ts);
            $secret = $brain === 'alab-apparel' ? 'alab-secret' : 'cbg-secret';
            $this->assertContains('X-CLBrain-Signature: sha256='.hash_hmac('sha256', $ts[1].'.'.$p['body'], $secret), $p['headers']);
            $this->assertContains('X-CLBrain-Source: clauth', $p['headers']);
        }

        $this->artisan('clbrain:orgs status')->expectsOutputToContain('[cakes-by-grace] pending 0, sent')->assertExitCode(0);
    }

    public function test_a_brain_without_a_secret_keeps_its_events_queued(): void
    {
        config(['clbrain.secrets' => []]);
        BrainFeed::forget();
        BrainFeed::useTransport(fn () => throw new \LogicException('must not send'));
        $this->grant($this->makeUser(), $this->cbg, 'member');
        $this->artisan('clbrain:orgs send')->expectsOutputToContain('no secret (CLBRAIN_SECRET_CAKES_BY_GRACE)')->assertExitCode(0);
        $this->assertSame(0, DB::table('clbrain_outbox')->where('status', 'sent')->count());
        $this->assertGreaterThan(0, DB::table('clbrain_outbox')->where('status', 'pending')->count());
    }

    public function test_a_plain_server_address_gets_the_org_events_path(): void
    {
        $this->connect('http://127.0.0.1:8787/');
        $this->assertSame('http://127.0.0.1:8787/v1/orgs/cakes-by-grace/events', BrainFeed::url('cakes-by-grace'));
    }
}
