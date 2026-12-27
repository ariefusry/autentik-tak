<?php

namespace App\Http\Controllers;

use App\Jobs\VerifyCertificateJob;
use App\Models\Certificate;
use App\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Internal certificate check. Open to admins, students and guests.
 */
class InternalCheckController extends Controller
{
    public function create()
    {
        $events = Event::orderBy('event_name')->get(['id', 'event_name', 'organizer', 'event_date', 'start_date']);

        $attendance = session('attendance');
        $earlier = $attendance
            ? (new Certificate(['certificate_type' => 'internal', 'event_id' => $attendance['event_id'], 'nim' => $attendance['nim']]))->earlierChecks(Auth::user())
            : collect();

        return view('internal.form', compact('events', 'earlier'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'event_id' => 'required|integer|exists:events,id',
            'nim' => 'required|string|max:50',
            'berkas' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);

        $event = Event::findOrFail($data['event_id']);
        $nim = trim($data['nim']);
        $present = $event->presentParticipant($nim) !== null;

        // Without a file the database answers at once. That is attendance, not proof
        // that a certificate is authentic, so no verdict is stored.
        if (!$request->hasFile('berkas')) {
            return redirect()->route('internal.create')
                ->withInput($request->only('event_id', 'nim'))
                ->with('attendance', ['present' => $present, 'event_id' => $event->id, 'event' => $event->event_name, 'nim' => $nim]);
        }

        $certificate = new Certificate([
            'user_id' => Auth::id(),
            'event_id' => $event->id,
            'public_token' => Str::random(48),
            'certificate_type' => 'internal',
            'nim' => $nim,
            // The participant's name stays hidden until it is found on the certificate
            'nama' => '-',
            'penyelenggara' => $event->organizer,
            'tahun_akademik' => $event->academic_year,
            'tanggal_kegiatan' => $event->event_date?->toDateString(),
            'tanggal_mulai' => $event->start_date?->toDateString(),
            'tanggal_selesai' => $event->end_date?->toDateString(),
            'nama_kegiatan' => $event->event_name,
            'nama_kegiatan_inggris' => $event->event_name_en,
            'final_score' => -1,
        ]);

        if (!$present) {
            $certificate->fill(['final_score' => 0, 'verdict' => 'tidak_pasti'])->save();
            $certificate->analysisResults()->create([
                'checks' => [['key' => 'attendance', 'status' => 'fail', 'code' => 'attendance_not_found', 'score' => null]],
                'analysis_version' => 'v2.0',
            ]);
        } else {
            $certificate->berkas = $request->file('berkas')->store('certificates', 'r2');
            $certificate->save();
            VerifyCertificateJob::dispatch($certificate->id);
        }

        return redirect()->route('internal.show', $certificate->public_token);
    }

    public function show(string $token)
    {
        $certificate = Certificate::where('public_token', $token)->firstOrFail();

        return response()
            ->view('internal.result', self::resultData($certificate))
            ->header('X-Robots-Tag', 'noindex')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public static function resultData(Certificate $certificate): array
    {
        return [
            'certificate' => $certificate,
            // The file is only read for people on the attendance list, so that part is known already
            'checks' => $certificate->analysisResults()->latest('id')->first()->checks
                ?? [['key' => 'attendance', 'status' => 'pass', 'code' => 'attendance_found', 'score' => null]],
        ];
    }
}
