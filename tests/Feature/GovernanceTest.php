<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GovernanceTest extends TestCase
{
    public function test_public_rosters_are_scoped_and_redacted(): void
    {
        config(['ims.api_base_url' => 'https://ims.test/api', 'ims.api_key' => 'test', 'ims.university_id' => 1]);
        Http::preventStrayRequests();
        Http::fake(['ims.test/api/governance*' => Http::response(['entity_id' => 1, 'data' => [[
            'slug' => 'panel', 'name' => 'Panel', 'category' => 'Panels', 'edition' => 'Private',
            'members' => [[
                'name' => 'Example', 'remarks' => 'Private',
                'role' => ['id' => 2, 'designation' => 'Member', 'other' => 'Private'],
                'contacts' => [
                    ['type' => 'email','value' => 'test@example.org', 'extra' => 'Private'],
                    ['type' => 'phone','value' => 'malformed'],
                ],
            ]],
        ]]])]);
        $this->getJson('/api/governance')->assertOk()->assertJsonMissingPath('data.0.members');
        $this->getJson('/api/governance?body=panel')->assertOk()->assertDontSee('Private')
            ->assertJsonCount(1, 'data.0.members.0.contacts');
        $this->getJson('/api/governance?body=wrong')->assertStatus(503);
        config(['ims.university_id' => 2]);
        $this->getJson('/api/governance')->assertStatus(503);
    }
}
