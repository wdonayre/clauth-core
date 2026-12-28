<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BrainFeed;
use CLBrain\Laravel\Brain;
use CLBrain\Setup;
use Illuminate\Support\Facades\DB;

/** clbrain/laravel 0.3.0 setup call in Clauth: organizations picker (id = slug) and settings sent by the Platform tab. */
class ClbrainSetupTest extends ClauthTestCase
{
    private const KEY = 'test-setup-key-0123456789abcdefghijklmnop';

    protected function setUp(): void
    {
        // The setup routes load at boot only when the key is set.
        putenv('CLBRAIN_SETUP_KEY='.self::KEY);
        $_ENV['CLBRAIN_SETUP_KEY'] = $_SERVER['CLBRAIN_SETUP_KEY'] = self::KEY;
        parent::setUp();
        BrainFeed::forget();
    }

    protected function tearDown(): void
    {
        putenv('CLBRAIN_SETUP_KEY');
        unset($_ENV['CLBRAIN_SETUP_KEY'], $_SERVER['CLBRAIN_SETUP_KEY']);
        BrainFeed::useTransport(null);
        parent::tearDown();
    }

    private function signed(string $method, string $path, string $body = ''): array
    {
        $ts = (string) time();

        return ['X-CLBrain-Timestamp' => $ts, 'X-CLBrain-Signature' => Setup::sign(self::KEY, $ts, $method, $path, $body), 'Content-Type' => 'application/json'];
    }

    public function test_setup_answers_401_without_a_signature(): void
    {
        $this->postJson('/clbrain/setup', [])->assertStatus(401);
        $this->call('POST', '/clbrain/setup', [], [], [], ['HTTP_X_CLBRAIN_TIMESTAMP' => (string) time(), 'HTTP_X_CLBRAIN_SIGNATURE' => 'sha256=00'], '{}')->assertStatus(401);
    }

    public function test_accounts_lists_organizations_by_slug_with_their_brain(): void
    {
        $r = $this->call('GET', '/clbrain/accounts', [], [], [], $this->server($this->signed('GET', '/clbrain/accounts')));
        $r->assertOk();
        $this->assertEqualsCanonicalizing([
            ['id' => 'alab-apparel', 'name' => 'Alab Apparel', 'brain' => null],
            ['id' => 'cakesbygrace', 'name' => 'CakesbyGrace', 'brain' => null],
        ], $r->json('accounts'));

        config(['clbrain.url_template' => 'http://brain.test/v1/orgs/{brain}/events', 'clbrain.orgs' => ['cakesbygrace' => 'cakesbygrace']]);
        BrainFeed::forget();
        $this->assertSame('cakesbygrace', collect(Brain::listAccounts())->firstWhere('id', 'cakesbygrace')['brain']);
        $this->assertNull(collect(Brain::listAccounts())->firstWhere('id', 'alab-apparel')['brain']);
    }

    public function test_settings_from_the_platform_tab_make_the_organization_send_to_its_brain(): void
    {
        $secret = str_repeat('s', 40);
        $body = json_encode(['brain' => 'cakesbygrace', 'url' => 'http://brain.test', 'source' => 'clauth', 'secret' => $secret, 'accounts' => ['cakesbygrace'], 'enabled' => true]);
        $this->call('POST', '/clbrain/setup', [], [], [], $this->server($this->signed('POST', '/clbrain/setup', $body)), $body)->assertOk()->assertJson(['ok' => true]);
        $this->assertSame(1, DB::table('clbrain_settings')->count());

        // Next request / command: the stored settings are laid over config.
        $this->app->forgetInstance(Brain::class);
        BrainFeed::forget();
        $posts = [];
        BrainFeed::useTransport(function (string $url, array $headers, string $b) use (&$posts) {
            $posts[] = compact('url', 'headers', 'b');

            return [201, '{"status":"saved"}'];
        });
        $this->assertTrue(BrainFeed::on());
        $this->assertSame('cakesbygrace', BrainFeed::brainFor($this->cbg->id));
        $this->assertNull(BrainFeed::brainFor($this->alab->id));

        $maria = $this->makeUser();
        $g = $this->grant($maria, $this->cbg, 'member');
        DB::table('clbrain_outbox')->delete();
        $g->update(['app_role_id' => $this->role('finance')->id]);
        $this->assertSame(1, DB::table('clbrain_outbox')->where('brain', 'cakesbygrace')->count());

        $this->artisan('clbrain:orgs send')->assertExitCode(0);
        $events = array_values(array_filter($posts, fn ($p) => str_ends_with($p['url'], '/events')));
        $this->assertCount(1, $events);
        $this->assertSame('http://brain.test/v1/orgs/cakesbygrace/events', $events[0]['url']);
        preg_match('/X-CLBrain-Timestamp: (\d+)/', implode("\n", $events[0]['headers']), $ts);
        $this->assertContains('X-CLBrain-Signature: sha256='.hash_hmac('sha256', $ts[1].'.'.$events[0]['b'], $secret), $events[0]['headers']);
    }

    /** @param array<string,string> $headers */
    private function server(array $headers): array
    {
        $out = [];
        foreach ($headers as $k => $v) {
            $out[$k === 'Content-Type' ? 'CONTENT_TYPE' : 'HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $out;
    }
}
