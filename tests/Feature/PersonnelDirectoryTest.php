<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PersonnelDirectoryTest extends TestCase
{
    public function test_diary_returns_only_supported_status_labels(): void
    {
        config(['ims.api_base_url' => 'https://ims.test/api', 'ims.api_key' => 'test-client']);
        Http::preventStrayRequests();
        Http::fake(['ims.test/api/personnels/directory*' => Http::response([
            'meta' => ['entity_id' => 10, 'order' => 'diary'],
            'data' => array_map(fn ($status) => [
                'name' => 'Example', 'status' => $status, 'leave_type' => 'Private reason',
                'support_staff' => $status === 'On Leave', 'grade' => 13,
                'personnel_type' => $status === 'Active' ? null : ($status === 'Other' ? 'Other' : 'Staff'),
                'teacher_id' => $status === 'Active' ? 'teacher-1' : '../invalid',
                'roles' => [], 'contacts' => [['type'=>'phone','value'=>'1234','primary'=>true]],
            ], ['On Leave', 'On Study Leave', 'Active', 'Other']),
        ])]);
        $this->getJson('/api/personnels/directory?entity_id=10&order=diary')->assertOk()
            ->assertJsonPath('data.0.contacts.0.primary',true)
            ->assertJsonPath('data.0.support_staff',true)->assertJsonMissingPath('data.1.support_staff')
            ->assertJsonMissingPath('data.0.grade')
            ->assertJsonPath('data.0.personnel_type', 'Staff')->assertJsonMissingPath('data.3.personnel_type')
            ->assertJsonPath('data.2.teacher_id','teacher-1')->assertJsonMissingPath('data.0.teacher_id')
            ->assertJsonPath('data.0.status', 'On Leave')->assertJsonPath('data.1.status', 'On Study Leave')
            ->assertJsonPath('data.2.status', 'Active')->assertJsonMissingPath('data.3.status')
            ->assertDontSee('Private reason');
        $this->getJson('/api/personnels/directory?entity_id=10')->assertOk()
            ->assertJsonMissingPath('data.0.status')->assertJsonMissingPath('data.0.personnel_type')
            ->assertJsonMissingPath('data.0.support_staff')
            ->assertJsonMissingPath('data.2.teacher_id');
    }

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
