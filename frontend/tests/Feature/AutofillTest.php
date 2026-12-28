<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AutofillTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'services.fastapi.url' => 'http://fastapi', 'services.fastapi.token' => 'rahasia']);
        Storage::fake('r2');
    }

    private function read(string $name = 'a.png')
    {
        return $this->postJson('/form/baca', ['berkas' => UploadedFile::fake()->image($name)]);
    }

    public function test_form_values_come_back_and_nothing_is_stored(): void
    {
        Http::fake(['fastapi/certificate/suggest' => Http::response(['nama_kegiatan' => 'Webinar Contoh', 'penyelenggara' => null, 'nama' => 'Budi'])]);

        $this->actingAs(User::factory()->create())->read()->assertOk()
            ->assertExactJson(['nama_kegiatan' => 'Webinar Contoh', 'penyelenggara' => null]);

        Http::assertSent(fn ($request) => $request->hasHeader('X-Service-Token', 'rahasia'));
        $this->assertSame([], Storage::disk('r2')->allFiles());
        $this->assertSame(0, Certificate::count());
    }

    public function test_guests_and_admins_cannot_use_it(): void
    {
        Http::fake();
        $this->read()->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->read();
        Http::assertNothingSent();
    }

    public function test_wrong_file_or_failing_service_gives_a_plain_error(): void
    {
        Http::fake(['*' => Http::response('rusak', 500)]);
        $this->actingAs(User::factory()->create())->read()->assertStatus(503);
        $this->postJson('/form/baca', ['berkas' => UploadedFile::fake()->create('a.txt', 1)])->assertUnprocessable();
    }
}
