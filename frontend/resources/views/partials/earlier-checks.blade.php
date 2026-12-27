{{-- Finished checks of the same file, or of the same event and person. Needs $earlier, newest first. --}}
@if ($earlier->isNotEmpty())
  @php
    $hash = isset($certificate) ? $certificate->file_hash : null;
    $sameNim = $earlier->every(fn ($check) => $check->nim) && $earlier->unique(fn ($check) => $check->event_id . '|' . $check->nim)->count() === 1
        && (!isset($certificate) || ($certificate->event_id == $earlier[0]->event_id && $certificate->nim === $earlier[0]->nim));
  @endphp
  <div class="mt-6 mb-6 p-4 rounded-xl border bg-yellow-100 border-yellow-400 text-yellow-800 dark:bg-yellow-900/30 dark:border-yellow-600 dark:text-yellow-300">
    <p class="text-lg font-bold">{{ __($sameNim ? 'internal.earlierTitle' : 'results.earlierTitle', ['count' => $earlier->count()]) }}</p>
    <ul class="mt-2 space-y-1">
      @foreach ($earlier->take(5) as $check)
        <li><a class="underline" href="{{ route(auth()->user()->isAdmin() ? 'admin.result.show' : 'result.show', $check->id) }}">{{ $check->created_at->format('d M Y, H:i') }}: {{ $check->status_text }}</a>@if ($hash && $check->file_hash) ({{ __($hash === $check->file_hash ? 'results.sameFile' : 'results.otherFile') }})@endif</li>
      @endforeach
    </ul>
  </div>
@endif
