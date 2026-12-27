<?php

namespace App\Services;

use App\Mail\InviteMail;
use App\Models\AccessProfile;
use App\Models\GrantOverride;
use App\Models\Organization;
use App\Models\Invite;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class Invites
{
    /** Creates an invite and returns [invite, plainToken]. */
    public static function create(array $data, ?User $by): array
    {
        $token = Str::random(48);
        $invite = Invite::create([
            'email' => mb_strtolower(trim($data['email'])),
            'name' => $data['name'],
            'organization_id' => $data['organization_id'] ?? null,
            'grants' => array_values($data['grants'] ?? []),
            'profiles' => array_values(array_map('intval', $data['profiles'] ?? [])) ?: null,
            'teams' => array_values($data['teams'] ?? []) ?: null,
            'fields' => ($data['fields'] ?? []) ?: null,
            'clauth_role' => $data['clauth_role'] ?? null,
            'is_org_admin' => (bool) ($data['is_org_admin'] ?? false),
            'org_role' => $data['org_role'] ?? null,
            'require_mfa' => (bool) ($data['require_mfa'] ?? false),
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDays(7),
            'invited_by' => $by?->id,
        ]);
        $user = User::firstOrCreate(['email' => $invite->email], ['name' => $invite->name, 'status' => 'invited']);
        Audit::log('user.invited', 'admin', $user, after: ['email' => $invite->email, 'grants' => $invite->grants], orgId: $invite->organization_id);

        return [$invite, $token];
    }

    /** Invite links open on the invited app's own sign-in domain when it has one. */
    public static function url(string $token, ?Invite $invite = null): string
    {
        return $invite ? Domains::urlFor($invite->primaryApp(), 'invite/'.$token) : route('invite.show', $token);
    }

    public static function send(Invite $invite, string $token): void
    {
        $link = self::url($token, $invite);
        $mail = Templates::mail('invite', $invite->organization, ['name' => $invite->name, 'email' => $invite->email, 'link' => $link,
            'app' => $invite->primaryApp()?->name, 'org' => $invite->organization?->name, 'inviter' => $invite->inviter?->name, 'note' => (string) ($invite->note ?? '')], User::where('email', $invite->email)->value('locale'));
        OrgMail::send($invite->organization, $invite->email, $mail ?? new InviteMail($invite, $link));
    }

    /** Joins the org, creates grants, applies admin roles; marks the invite used. */
    public static function apply(Invite $invite, User $user): void
    {
        if ($invite->organization_id) {
            // One write, so a new member joins with their role (one "joined" event for the brain, not joined + role changed).
            $user->organizations()->syncWithoutDetaching([$invite->organization_id => ['joined_at' => now()]
                + ($invite->org_role || $invite->is_org_admin ? ['role' => $invite->org_role ?: 'admin'] : [])]);
            // Profiles first, then any per-app roles picked in the invite as exceptions; then work out the grants.
            $org = Organization::find($invite->organization_id);
            foreach (AccessProfile::where('organization_id', $org->id)->whereIn('id', $invite->profiles ?? [])->pluck('id') as $pid) {
                $user->accessProfiles()->syncWithoutDetaching([$pid => ['assigned_by' => $invite->invited_by, 'assigned_at' => now()]]);
            }
            foreach ($invite->grants ?? [] as $g) {
                GrantOverride::updateOrCreate(
                    ['user_id' => $user->id, 'app_id' => $g['app_id'], 'organization_id' => $invite->organization_id],
                    ['app_role_id' => $g['role_id'], 'reason' => 'Chosen in the invite', 'set_by' => $invite->invited_by, 'set_at' => now()],
                );
            }
            $by = User::find($invite->invited_by);
            if ($invite->teams) {
                rescue(fn () => OrgData::setTeams($user, $org, $invite->teams, $by), report: true);
            }
            if ($invite->fields) {
                rescue(fn () => OrgData::setValues($user, $org, $invite->fields, $by), report: true);
            }
            Access::resolve($user, $org, 'invite accepted', $by);
            foreach (\App\Models\Application::whereIn('id', \App\Models\Grant::where('user_id', $user->id)->where('organization_id', $org->id)->pluck('app_id'))->get() as $app) {
                Webhooks::emit($app, 'invite.accepted', ['user' => Webhooks::user($user), 'org' => $org->slug, 'invite' => (string) $invite->id, 'data' => $invite->data ?? null]);
            }
        }
        if ($invite->clauth_role === 'owner') {
            $user->forceFill(['clauth_role' => 'owner'])->save();
        }
        $invite->update(['accepted_at' => now()]);
        Audit::log('user.invite_accepted', 'admin', $user, after: ['invite' => $invite->id], orgId: $invite->organization_id, actorId: $user->id, actorType: 'user');
    }
}
