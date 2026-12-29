<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        putenv('ADMIN_PASSWORD');
        parent::tearDown();
    }

    public function test_running_twice_leaves_one_admin_and_one_event(): void
    {
        putenv('ADMIN_PASSWORD=a-long-test-password');
        $this->seed(DemoSeeder::class);
        $this->seed(DemoSeeder::class);

        $admin = User::sole();
        $this->assertTrue($admin->isAdmin());
        $this->assertTrue(Hash::check('a-long-test-password', $admin->password));
        $this->assertSame(3, Event::sole()->participants()->count());
        $this->assertDatabaseHas('event_participants', ['nim' => '0000000001', 'participant_name' => 'Budi Santoso']);
    }

    public function test_a_short_password_creates_no_admin(): void
    {
        putenv('ADMIN_PASSWORD=admin');
        try {
            $this->seed(DemoSeeder::class);
            $this->fail('The seeder accepted a short password.');
        } catch (RuntimeException) {
            $this->assertSame(0, User::count());
        }
    }
}
