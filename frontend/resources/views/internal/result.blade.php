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
    <div id="internalResult" class="max-w-2xl mx-auto glass-card-strong rounded-2xl p-8 mb-16">
      <h1 class="text-2xl font-bold text-[#222223] dark:text-[#FEFEFE] mb-2">{{ __('internal.resultTitle') }}</h1>
      <p role="status" class="text-3xl font-extrabold {{ $color }}">{{ $certificate->status_text }}</p>
      @if ($certificate->unclear_note)
        <p class="mt-1 text-lg font-medium text-[#222223] dark:text-[#FEFEFE]">{{ $certificate->unclear_note }}</p>
      @endif

      @if ($status !== 'pending' && $score = $certificate->check_score)
        <p class="mt-1 text-[#222223] dark:text-[#FEFEFE]">{{ __('results.checkScore') }}: {{ $score[2] }}% ({{ __('results.checkPoints', ['points' => $score[0], 'total' => $score[1]]) }})</p>
      @endif

      @if ($status === 'pending')
        @include('partials.progress')
      @endif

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
      @include('partials.earlier-checks', ['earlier' => $certificate->earlierChecks(auth()->user())])
      <a href="{{ route('internal.create') }}" class="inline-block mt-8 px-6 py-3 bg-[#B62A2D] text-white rounded-lg font-semibold hover:bg-[#9a2426] transition-colors">{{ __('internal.again') }}</a>
    </div>
  </div>
</div>
@endsection
