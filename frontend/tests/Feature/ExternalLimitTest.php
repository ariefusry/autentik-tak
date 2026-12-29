<?php

namespace Tests\Feature;

use App\Jobs\VerifyCertificateJob;
use App\Models\Certificate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ExternalLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        Storage::fake('r2');
        Queue::fake();
    }

    private function limits(int $perHour, int $sitePerDay): void
    {
        config(['services.external_checks' => ['per_hour' => $perHour, 'site_per_day' => $sitePerDay]]);
    }

    private function submit(User $user, array $changes = [])
    {
        return $this->actingAs($user)->post('/form', $changes + [
            'nama' => 'Budi Santoso', 'penyelenggara' => 'Laboratorium Contoh', 'nama_kegiatan' => 'Webinar Contoh', 'tanggal_kegiatan' => '2024-10-01',
            'berkas' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'),
        ]);
    }

    public function test_an_account_waits_after_its_hourly_checks(): void
    {
        $this->limits(2, 0);
        [$user, $other] = User::factory(2)->create();
        $this->submit($user)->assertSessionHasNoErrors();
        $this->submit($user)->assertSessionHasNoErrors();

        $this->submit($user)->assertSessionHasErrors(['limit' => 'Maksimal 2 cek eksternal per jam untuk setiap akun. Coba lagi dalam 60 menit.']);
        $this->assertSame(2, Certificate::count());
        $this->assertCount(2, Storage::disk('r2')->allFiles());
        Queue::assertPushed(VerifyCertificateJob::class, 2);

        $this->submit($other)->assertSessionHasNoErrors();
        $this->travel(61)->minutes();
        $this->submit($user)->assertSessionHasNoErrors();
    }

    public function test_new_accounts_do_not_get_around_the_daily_site_limit(): void
    {
        $this->limits(5, 2);
        User::factory(2)->create()->each(fn ($user) => $this->submit($user)->assertSessionHasNoErrors());

        $this->submit(User::factory()->create())->assertSessionHasErrors('limit');
        $this->assertSame(2, Certificate::count());
    }

    public function test_a_form_with_errors_does_not_count(): void
    {
        $this->limits(1, 1);
        $user = User::factory()->create();
        $this->submit($user, ['nama' => ''])->assertSessionHasErrors('nama');
        $this->submit($user)->assertSessionHasNoErrors();
    }
}
