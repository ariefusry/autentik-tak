{{-- Finished checks of the same certificate. Needs $earlier, newest first. --}}
@if ($earlier->isNotEmpty())
  <div class="mt-6 mb-6 p-4 rounded-xl border bg-yellow-100 border-yellow-400 text-yellow-800 dark:bg-yellow-900/30 dark:border-yellow-600 dark:text-yellow-300">
    <p class="text-lg font-bold">{{ __('results.earlierTitle', ['count' => $earlier->count()]) }}</p>
    <ul class="mt-2 space-y-1">
      @foreach ($earlier->take(5) as $check)
        <li><a class="underline" href="{{ route(auth()->user()->isAdmin() ? 'admin.result.show' : 'result.show', $check->id) }}">{{ $check->created_at->format('d M Y, H:i') }}: {{ $check->status_text }}</a></li>
      @endforeach
    </ul>
  </div>
@endif
