<?php

namespace Tests\Feature;

use App\Livewire\Events\Form;
use App\Livewire\Member\Events\Profile as MemberEventProfile;
use App\Livewire\Member\EventsV2\Browse;
use App\Models\ActivityType;
use App\Models\Event;
use App\Models\Location;
use App\Models\User;
use App\Services\PointsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class EventAudienceTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['event.view', 'event.create', 'event.edit', 'event.profile'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $this->admin = User::factory()->create([
            'user_type' => 'admin',
        ]);
        $this->admin->givePermissionTo([
            'event.view',
            'event.create',
            'event.edit',
            'event.profile',
        ]);

        $this->location = Location::query()->create([
            'name' => 'Hope Hall',
            'is_active' => true,
            'location_code' => 'LOC-AUD-001',
        ]);

        ActivityType::query()->create([
            'name' => PointsService::ACTIVITY_EVENT_ATTEND,
            'description' => 'Member attend event',
            'is_active' => true,
        ]);

        ActivityType::query()->create([
            'name' => PointsService::ACTIVITY_EVENT_JOIN,
            'description' => 'Member join event',
            'is_active' => true,
        ]);
    }

    public function test_create_form_defaults_audience_to_all_and_persists_selection(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(Form::class, [
            'location_code' => $this->location->location_code,
        ])
            ->assertSet('audience', Event::AUDIENCE_ALL)
            ->set('title', 'Workers Meetup')
            ->set('start_date', now()->addDay()->format('Y-m-d'))
            ->set('start_time', '10:00')
            ->set('end_date', now()->addDay()->format('Y-m-d'))
            ->set('end_time', '12:00')
            ->set('status', 'published')
            ->set('audience', Event::AUDIENCE_MIGRANT_WORKER)
            ->call('save')
            ->assertRedirect(route('admin.locations.events.index', $this->location->location_code));

        $this->assertDatabaseHas('events', [
            'title' => 'Workers Meetup',
            'audience' => Event::AUDIENCE_MIGRANT_WORKER,
        ]);
    }

    public function test_edit_form_loads_and_updates_audience(): void
    {
        $this->actingAs($this->admin);

        $event = $this->createEvent([
            'audience' => Event::AUDIENCE_ALL,
        ]);

        Livewire::test(Form::class, [
            'location_code' => $this->location->location_code,
            'id' => $event->id,
        ])
            ->assertSet('audience', Event::AUDIENCE_ALL)
            ->set('audience', Event::AUDIENCE_MIGRANT_DOMESTIC_WORKER)
            ->call('save')
            ->assertRedirect(route('admin.locations.events.index', $this->location->location_code));

        $this->assertDatabaseHas('events', [
            'id' => $event->id,
            'audience' => Event::AUDIENCE_MIGRANT_DOMESTIC_WORKER,
        ]);
    }

    public function test_scan_allows_matching_work_type_and_rejects_mismatch(): void
    {
        $event = $this->createEvent([
            'audience' => Event::AUDIENCE_MIGRANT_WORKER,
        ]);

        $matchingMember = User::factory()->create([
            'user_type' => 'member',
            'qr_code' => 'QR-MATCH-MW',
            'type_of_work' => 'Migrant worker',
            'total_points' => 0,
        ]);

        $mismatchedMember = User::factory()->create([
            'user_type' => 'member',
            'qr_code' => 'QR-MISMATCH-MDW',
            'type_of_work' => 'Migrant domestic worker',
            'total_points' => 0,
        ]);

        $customMember = User::factory()->create([
            'user_type' => 'member',
            'qr_code' => 'QR-CUSTOM',
            'type_of_work' => 'Construction',
            'total_points' => 0,
        ]);

        $this->postJson('/api/event-registration/scan', [
            'event_code' => $event->event_code,
            'qr_code' => $matchingMember->qr_code,
            'source' => 'admin',
        ])
            ->assertCreated()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('event_registrations', [
            'user_id' => $matchingMember->id,
            'event_id' => $event->id,
            'status' => 'attended',
        ]);

        $this->postJson('/api/event-registration/scan', [
            'event_code' => $event->event_code,
            'qr_code' => $mismatchedMember->qr_code,
            'source' => 'admin',
        ])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonFragment(['message' => $event->audienceRestrictionMessage()]);

        $this->postJson('/api/event-registration/scan', [
            'event_code' => $event->event_code,
            'qr_code' => $customMember->qr_code,
            'source' => 'admin',
        ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertDatabaseMissing('event_registrations', [
            'user_id' => $mismatchedMember->id,
            'event_id' => $event->id,
        ]);

        $this->assertDatabaseMissing('event_registrations', [
            'user_id' => $customMember->id,
            'event_id' => $event->id,
        ]);
    }

    public function test_scan_allows_all_audience_for_any_work_type(): void
    {
        $event = $this->createEvent([
            'audience' => Event::AUDIENCE_ALL,
        ]);

        $domesticWorker = User::factory()->create([
            'user_type' => 'member',
            'qr_code' => 'QR-ALL-MDW',
            'type_of_work' => 'Migrant domestic worker',
            'total_points' => 0,
        ]);

        $this->postJson('/api/event-registration/scan', [
            'event_code' => $event->event_code,
            'qr_code' => $domesticWorker->qr_code,
            'source' => 'admin',
        ])
            ->assertCreated()
            ->assertJsonPath('success', true);
    }

    public function test_member_browse_only_shows_matching_audience_events(): void
    {
        $member = User::factory()->create([
            'user_type' => 'member',
            'type_of_work' => 'Migrant worker',
        ]);

        $openToAll = $this->createEvent([
            'title' => 'Open Community Day',
            'audience' => Event::AUDIENCE_ALL,
        ]);

        $workersOnly = $this->createEvent([
            'title' => 'Workers Skills Workshop',
            'audience' => Event::AUDIENCE_MIGRANT_WORKER,
        ]);

        $domesticOnly = $this->createEvent([
            'title' => 'Domestic Worker Gathering',
            'audience' => Event::AUDIENCE_MIGRANT_DOMESTIC_WORKER,
        ]);

        $this->actingAs($member);

        Livewire::test(Browse::class)
            ->assertSee('Open Community Day')
            ->assertSee('Workers Skills Workshop')
            ->assertDontSee('Domestic Worker Gathering');

        $this->assertTrue($openToAll->isOpenToMember($member));
        $this->assertTrue($workersOnly->isOpenToMember($member));
        $this->assertFalse($domesticOnly->isOpenToMember($member));
    }

    public function test_mismatched_member_cannot_join_restricted_event(): void
    {
        $member = User::factory()->create([
            'user_type' => 'member',
            'type_of_work' => 'Migrant worker',
        ]);

        $event = $this->createEvent([
            'title' => 'Domestic Only Session',
            'audience' => Event::AUDIENCE_MIGRANT_DOMESTIC_WORKER,
        ]);

        $this->actingAs($member);

        Livewire::test(MemberEventProfile::class, [
            'event_code' => $event->event_code,
        ])
            ->assertSee($event->audienceRestrictionMessage())
            ->call('join');

        $this->assertDatabaseMissing('event_registrations', [
            'user_id' => $member->id,
            'event_id' => $event->id,
        ]);
    }

    public function test_matching_member_can_join_restricted_event(): void
    {
        $member = User::factory()->create([
            'user_type' => 'member',
            'type_of_work' => 'Migrant domestic worker',
        ]);

        $event = $this->createEvent([
            'title' => 'Domestic Only Session',
            'audience' => Event::AUDIENCE_MIGRANT_DOMESTIC_WORKER,
        ]);

        $this->actingAs($member);

        Livewire::test(MemberEventProfile::class, [
            'event_code' => $event->event_code,
        ])
            ->call('join');

        $this->assertDatabaseHas('event_registrations', [
            'user_id' => $member->id,
            'event_id' => $event->id,
            'status' => 'registered',
        ]);
    }

    protected function createEvent(array $overrides = []): Event
    {
        return Event::query()->create(array_merge([
            'location_id' => $this->location->id,
            'created_by' => $this->admin->id,
            'title' => 'Community Fair',
            'description' => 'A gathering for members',
            'start_date' => now()->addDay()->setTime(10, 0),
            'end_date' => now()->addDay()->setTime(13, 0),
            'venue' => 'Main Hall',
            'max_participants' => 50,
            'status' => 'published',
            'audience' => Event::AUDIENCE_ALL,
        ], $overrides));
    }
}
