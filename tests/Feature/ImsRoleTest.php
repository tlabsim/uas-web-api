<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureLoggedInAndDBRoleSelected;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ImsRoleTest extends TestCase
{
    private function check(?string $token = 'sample')
    {
        config(['ims.sso_issuer' => 'https://ims.example.test', 'ims.dashboard_client' => 'dashboard']);
        $request = Request::create('/', 'POST', [], ['ims_access_token' => 'ignored']);
        $request->headers->set('X-IMS-Assignment', '2');
        if ($token) {
            $request->headers->set('Authorization', 'Bearer '.$token);
        }

        return app(EnsureLoggedInAndDBRoleSelected::class)->handle($request,
            fn ($request) => response()->json(['scope' => $request->attributes->get('current_role_scope')]),
            'web_curator');
    }

    public function test_only_verified_active_role_provides_scope(): void
    {
        $role = ['assignment_id' => 2, 'name' => 'Renamed editor', 'module' => 'web_curator', 'scope_entity_id' => 12];
        $claims = ['sub' => '1', 'name' => 'Editor', 'client_id' => 'dashboard', 'scopes' => ['identity', 'roles.read', 'roles.act'], 'db_roles' => [$role]];
        $sequence = Http::fakeSequence();
        foreach ([
            ['client_id' => 'other'],
            ['name' => null],
            ['scopes' => ['identity', 'roles.read']],
            ['db_roles' => []],
            ['db_roles' => [['assignment_id' => 3] + $role]],
            ['db_roles' => [['name' => 'Web Curator', 'module' => 'hall_management'] + $role]],
            ['db_roles' => [['scope_entity_id' => null] + $role]],
            ['db_roles' => [['is_active' => false] + $role]],
        ] as $change) {
            $sequence->push($change + $claims);
            $this->assertSame(403, $this->check()->status());
        }
        $sequence->push($claims);
        $this->assertSame(12, $this->check()->getData()->scope);
    }

    public function test_input_tokens_are_ignored_and_ims_failure_denies_access(): void
    {
        Http::fakeSequence()->pushStatus(401)->pushStatus(503);
        $this->assertSame(401, $this->check(null)->status());
        Http::assertNothingSent();
        $this->assertSame(401, $this->check()->status());
        $this->assertSame(503, $this->check()->status());
    }
}
