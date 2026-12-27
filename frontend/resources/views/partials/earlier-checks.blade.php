{{-- Finished checks of the same file, or of the same event and person. Needs $earlier, newest first. --}}
@if ($earlier->isNotEmpty())
  @php
    $hash = isset($certificate) ? $certificate->file_hash : null;
    $sameNim = $earlier->every(fn ($check) => $check->nim) && $earlier->unique(fn ($check) => $check->event_id . '|' . $check->nim)->count() === 1
        && (!isset($certificate) || ($certificate->event_id == $earlier[0]->event_id && $certificate->nim === $earlier[0]->nim));
  @endphp
  <div class="mt-6 mb-6 p-4 rounded-xl border border-gray-300 text-gray-700 dark:border-gray-600 dark:text-gray-300">
    <p class="font-bold">{{ __($sameNim ? 'internal.earlierTitle' : 'results.earlierTitle', ['count' => $earlier->count()]) }}</p>
    @isset($certificate)
      <p class="mt-1 text-sm">{{ __('results.earlierNote') }}</p>
    @endisset
    <ul class="mt-2 space-y-1">
      @foreach ($earlier->take(5) as $check)
        <li><a class="underline" href="{{ route(auth()->user()->isAdmin() ? 'admin.result.show' : 'result.show', $check->id) }}">{{ $check->created_at->format('d M Y, H:i') }}: {{ $check->status_text }}</a>@if ($hash && $hash === $check->file_hash) ({{ __('results.sameFile') }})@endif</li>
      @endforeach
    </ul>
  </div>
@endif
