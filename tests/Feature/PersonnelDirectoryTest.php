<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PersonnelDirectoryTest extends TestCase
{
    public function test_directory_forwards_only_the_entity_and_returns_only_public_fields(): void
    {
        config(['ims.api_base_url' => 'https://ims.test/api', 'ims.api_key' => 'test-client']);
        Http::preventStrayRequests();
        Http::fake(['ims.test/api/personnels/directory*' => Http::sequence()
            ->push(['meta' => ['entity_id' => 10], 'data' => [[
                'name' => 'Example', 'pin' => 'private', 'photo_url' => null, 'designation' => 'Officer',
                'roles' => [['title' => 'Section Officer', 'label' => 'Section Officer', 'order' => 1, 'id' => 42]],
                'contacts' => [['type' => 'phone', 'value' => '01712345678', 'personnel_id' => 'hidden']],
            ]]])
            ->push(['message' => 'internal details'], 403)]);

        $route = '/api/personnels/directory';
        $this->getJson($route)->assertUnprocessable();
        $this->getJson($route.'?entity_id=10&include=all')->assertOk()
            ->assertJsonPath('data.0.contacts.0.value', '01712345678')
            ->assertJsonMissingPath('data.0.pin')->assertJsonMissingPath('data.0.roles.0.id')
            ->assertJsonMissingPath('data.0.contacts.0.personnel_id');
        Http::assertSent(fn ($request) => $request->url() === 'https://ims.test/api/personnels/directory?entity_id=10'
            && $request->hasHeader('X-API-KEY', 'test-client'));
        $this->getJson($route.'?entity_id=10')->assertStatus(503)->assertDontSee('internal details');
    }
}
