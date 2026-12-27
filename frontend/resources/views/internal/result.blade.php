@extends('layouts.app')
@section('content')
@php
  $status = $certificate->overall_status;
  $color = [
    'verified' => 'text-green-700 dark:text-green-400',
    'not_verified' => 'text-red-700 dark:text-red-400',
    'suspicious' => 'text-yellow-700 dark:text-yellow-400',
  ][$status] ?? 'text-gray-700 dark:text-gray-300';
@endphp
<div class="min-h-screen pt-24 pb-0 relative overflow-hidden">
  @include('components.animated-background', ['showWatermark' => false])

  <div class="container mx-auto px-6 relative z-10">
    <div id="internalResult" data-status="{{ $status }}" class="max-w-2xl mx-auto glass-card-strong rounded-2xl p-8 mb-16">
      <h1 class="text-2xl font-bold text-[#222223] dark:text-[#FEFEFE] mb-2">{{ __('internal.resultTitle') }}</h1>
      <p role="status" class="text-3xl font-extrabold {{ $color }}">{{ $certificate->status_text }}</p>

      @if ($status === 'pending')
        <div id="progress" data-elapsed="{{ (int) $certificate->created_at->diffInSeconds(now()) }}" class="mt-6 p-6 rounded-xl border-2 border-blue-400 bg-blue-50 dark:border-blue-500 dark:bg-blue-900/30 flex items-center gap-5">
          <span aria-hidden="true" class="flex-shrink-0 w-12 h-12 rounded-full border-4 border-blue-200 border-t-blue-600 dark:border-blue-800 dark:border-t-blue-300 animate-spin"></span>
          <div>
            <p class="text-xl font-bold text-blue-900 dark:text-blue-100">{{ __('internal.reading') }}</p>
            <p class="mt-1 text-base text-blue-900 dark:text-blue-100">{{ __('internal.readingHint') }}</p>
            <p class="mt-2 text-base font-semibold text-blue-900 dark:text-blue-100">{{ __('internal.elapsed') }} <span id="elapsed" class="tabular-nums">0:00</span></p>
            <p id="slow" hidden class="mt-2 text-base text-blue-900 dark:text-blue-100">{{ __('internal.slow') }}</p>
          </div>
        </div>
      @endif

      @include('partials.earlier-checks', ['earlier' => $certificate->earlierChecks(auth()->user())])

      <dl class="mt-6 grid grid-cols-1 sm:grid-cols-2 gap-4 text-[#222223] dark:text-[#FEFEFE]">
        <div><dt class="text-sm text-gray-600 dark:text-gray-300">{{ __('form.eventName') }}</dt><dd class="font-medium">{{ $certificate->nama_kegiatan }}</dd></div>
        <div><dt class="text-sm text-gray-600 dark:text-gray-300">{{ __('form.nim') }}</dt><dd class="font-medium">{{ $certificate->nim }}</dd></div>
        @if ($certificate->nama !== '-')
          <div><dt class="text-sm text-gray-600 dark:text-gray-300">{{ __('form.name') }}</dt><dd class="font-medium">{{ $certificate->nama }}</dd></div>
        @endif
      </dl>

      <div class="mt-8">
        @include('partials.checks')
        @if ($status === 'failed')
          <p class="pt-3 border-t border-gray-200 dark:border-gray-700 text-gray-600 dark:text-gray-300">{{ __('results.failedDesc') }}</p>
        @endif
      </div>

      @if ($status === 'verified')
        <p class="mt-6 text-sm text-gray-600 dark:text-gray-300">{{ __('internal.ownerNote') }}</p>
      @endif
      <a href="{{ route('internal.create') }}" class="inline-block mt-8 px-6 py-3 bg-[#B62A2D] text-white rounded-lg font-semibold hover:bg-[#9a2426] transition-colors">{{ __('internal.again') }}</a>
    </div>
  </div>
</div>
@if ($status === 'pending')
<script>
  const loadedAt = Date.now();
  const startedWith = Number(document.getElementById('progress').dataset.elapsed);
  const showElapsed = () => {
    const seconds = startedWith + Math.floor((Date.now() - loadedAt) / 1000);
    document.getElementById('elapsed').textContent = `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
    document.getElementById('slow').hidden = seconds < 120;
  };
  showElapsed();
  const clock = setInterval(showElapsed, 1000);

  // Ask in the background and swap the card once, so the page never reloads
  const timer = setInterval(async () => {
    const response = await fetch(window.location.href).catch(() => null);
    if (!response?.ok) return;
    const page = new DOMParser().parseFromString(await response.text(), 'text/html');
    const result = page.getElementById('internalResult');
    if (!result || result.dataset.status === 'pending') return;
    clearInterval(timer);
    clearInterval(clock);
    document.getElementById('internalResult').replaceWith(result);
  }, 4000);
</script>
@endif
@endsection
