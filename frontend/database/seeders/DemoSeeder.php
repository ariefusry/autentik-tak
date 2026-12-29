<?php

namespace Database\Seeders;

use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/** Fictional data for the public demo. Safe to run again. */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $password = (string) getenv('ADMIN_PASSWORD');
        if (strlen($password) < 12) {
            throw new RuntimeException('Set ADMIN_PASSWORD to at least 12 characters first.');
        }

        $admin = User::updateOrCreate(
            ['email' => 'admin@contoh.id'],
            ['name' => 'Admin TAK', 'password' => $password, 'role' => 'admin'],
        );

        $event = Event::updateOrCreate(
            ['event_name' => 'Webinar Keamanan Data dan Kecerdasan Buatan'],
            [
                'uploaded_by' => $admin->id,
                'organizer' => 'Laboratorium Contoh',
                'event_date' => '2024-10-01',
                'academic_year' => '2024/2025',
            ],
        );

        foreach (['0000000001' => 'Budi Santoso', '0000000002' => 'Siti Rahmawati', '0000000003' => 'Andi Pratama'] as $nim => $name) {
            $event->participants()->updateOrCreate(['nim' => (string) $nim], ['participant_name' => $name]);
        }
    }
}
