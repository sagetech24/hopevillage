<?php

namespace Tests\Feature;

use App\Livewire\Events\Participants;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class EventParticipantsExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_export_includes_fin_next_to_name_and_contact_number(): void
    {
        $admin = User::factory()->create(['user_type' => 'admin']);
        $this->actingAs($admin);

        $location = Location::query()->create([
            'name' => 'Hope Village Hall',
            'is_active' => true,
            'location_code' => 'LOC-EXPORT',
        ]);

        $event = Event::query()->create([
            'location_id' => $location->id,
            'created_by' => $admin->id,
            'title' => 'Export Night',
            'start_date' => now()->subDay(),
            'end_date' => now()->subDay()->addHours(2),
            'status' => 'published',
        ]);

        $attendees = [
            ['Short Fin', '123W', '91110001'],
            ['Full Fin', 'F1234567X', '91110002'],
            ['No Fin', null, '91110003'],
        ];

        foreach ($attendees as $index => [$name, $fin, $phone]) {
            $member = User::factory()->create([
                'user_type' => 'member',
                'name' => $name,
                'fin' => $fin,
                'whatsapp_number' => $phone,
                'qr_code' => 'EXPORT00'.$index,
            ]);

            EventRegistration::query()->create([
                'user_id' => $member->id,
                'event_id' => $event->id,
                'type' => 'app',
                'status' => 'attended',
                'registered_at' => now()->subDay(),
                'attended_at' => now()->subMinutes($index),
            ]);
        }

        $response = Livewire::test(Participants::class, ['event_code' => $event->event_code])
            ->call('exportCsv');

        $response->assertFileDownloaded();
        $csv = base64_decode($response->effects['download']['content'] ?? '');
        $rows = array_map('str_getcsv', explode("\n", trim($csv)));

        $this->assertSame(
            ['name', 'fin', 'contact_number', 'event_name', 'access_type', 'status', 'date_time'],
            $rows[0]
        );
        $this->assertSame(
            [
                ['Short Fin', '123W', '91110001'],
                ['Full Fin', '567X', '91110002'],
                ['No Fin', '', '91110003'],
            ],
            array_map(fn (array $row) => array_slice($row, 0, 3), array_slice($rows, 1))
        );
    }
}
