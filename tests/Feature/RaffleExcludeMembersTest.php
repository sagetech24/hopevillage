<?php

namespace Tests\Feature;

use App\Livewire\Raffle\RouletteV2;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class RaffleExcludeMembersTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::findOrCreate('can_manage_lucky_draw', 'web');

        $this->admin = User::factory()->create([
            'user_type' => 'admin',
        ]);
        $this->admin->givePermissionTo('can_manage_lucky_draw');

        $this->location = Location::query()->create([
            'name' => 'Hope Hall',
            'is_active' => true,
            'location_code' => 'LOC-RAF-001',
        ]);
    }

    public function test_guest_cannot_open_raffle_page(): void
    {
        $this->get(route('admin.raffle'))
            ->assertRedirect(route('login'));
    }

    public function test_member_cannot_open_raffle_page(): void
    {
        $member = User::factory()->create([
            'user_type' => 'member',
        ]);

        $this->actingAs($member)
            ->get(route('admin.raffle'))
            ->assertForbidden();
    }

    public function test_admin_with_lucky_draw_permission_can_open_raffle_page(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.raffle'))
            ->assertOk()
            ->assertSee('Luck Draw Spinning Wheel');
    }

    public function test_admin_without_lucky_draw_permission_cannot_use_raffle_page(): void
    {
        $admin = User::factory()->create([
            'user_type' => 'admin',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.raffle'))
            ->assertForbidden();
    }

    public function test_sync_persisted_exclusions_removes_attendee_from_entries(): void
    {
        $event = $this->createEvent();
        $keep = $this->attendMember($event, [
            'name' => 'Keep Member',
            'qr_code' => 'QR-KEEP-001',
        ]);
        $exclude = $this->attendMember($event, [
            'name' => 'Test Account',
            'qr_code' => 'QR-TEST-001',
        ]);

        $component = Livewire::actingAs($this->admin)
            ->test(RouletteV2::class)
            ->set('source', 'event_attendees')
            ->set('selectedEventId', $event->id);

        $this->assertEqualsCanonicalizing(
            ['QR-KEEP-001', 'QR-TEST-001'],
            $component->get('entries')
        );

        $component->call('syncPersistedExcludedFromClient', ['qr-test-001']);

        $this->assertSame(['QR-KEEP-001'], $component->get('entries'));
        $component->assertDontSee('QR-TEST-001');

        $this->assertSame('Keep Member', $keep->name);
        $this->assertSame('Test Account', $exclude->name);
    }

    public function test_search_returns_only_attended_members_of_the_selected_event(): void
    {
        $event = $this->createEvent(['title' => 'Lucky Draw Night']);
        $otherEvent = $this->createEvent(['title' => 'Other Night']);

        $attended = $this->attendMember($event, [
            'name' => 'Attended Searchable',
            'email' => 'attended-search@example.com',
            'qr_code' => 'QR-ATTEND-001',
            'fin' => 'F1234A',
        ]);
        $this->attendMember($otherEvent, [
            'name' => 'Attended Searchable Other',
            'email' => 'other-search@example.com',
            'qr_code' => 'QR-OTHER-001',
        ]);

        $registeredOnly = User::factory()->create([
            'user_type' => 'member',
            'name' => 'Attended Searchable Registered',
            'qr_code' => 'QR-REG-001',
        ]);
        EventRegistration::query()->create([
            'user_id' => $registeredOnly->id,
            'event_id' => $event->id,
            'type' => 'app',
            'status' => 'registered',
            'registered_at' => now(),
        ]);

        $component = Livewire::actingAs($this->admin)
            ->test(RouletteV2::class)
            ->set('source', 'event_attendees')
            ->set('selectedEventId', $event->id);

        $results = $component->instance()->searchEventAttendeesForExclusion('Searchable');

        $this->assertCount(1, $results);
        $this->assertSame('QR-ATTEND-001', $results[0]['qr_code']);
        $this->assertSame($attended->name, $results[0]['name']);
    }

    public function test_resolve_excluded_members_returns_selected_event_attendee_details(): void
    {
        $event = $this->createEvent();
        $member = $this->attendMember($event, [
            'name' => 'Excluded Detail',
            'email' => 'excluded-detail@example.com',
            'qr_code' => 'QR-EXCLUDE-DETAIL',
        ]);

        $component = Livewire::actingAs($this->admin)
            ->test(RouletteV2::class)
            ->set('source', 'event_attendees')
            ->set('selectedEventId', $event->id);

        $results = $component->instance()->resolveExcludedMembers(['qr-exclude-detail']);

        $this->assertCount(1, $results);
        $this->assertSame('QR-EXCLUDE-DETAIL', $results[0]['qr_code']);
        $this->assertSame($member->name, $results[0]['name']);
        $this->assertSame($member->email, $results[0]['email']);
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

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function attendMember(Event $event, array $attributes = []): User
    {
        $member = User::factory()->create(array_merge([
            'user_type' => 'member',
            'type_of_work' => 'Migrant worker',
            'total_points' => 0,
        ], $attributes));

        EventRegistration::query()->create([
            'user_id' => $member->id,
            'event_id' => $event->id,
            'type' => 'manual',
            'status' => 'attended',
            'registered_at' => now(),
            'attended_at' => now(),
        ]);

        return $member;
    }
}
