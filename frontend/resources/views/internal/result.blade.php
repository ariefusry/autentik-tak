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
    <div class="max-w-2xl mx-auto glass-card-strong rounded-2xl p-8 mb-16">
      <h1 class="text-2xl font-bold text-[#222223] dark:text-[#FEFEFE] mb-2">{{ __('internal.resultTitle') }}</h1>
      <p role="status" class="text-3xl font-extrabold {{ $color }}">{{ $certificate->status_text }}</p>

      <dl class="mt-6 grid grid-cols-1 sm:grid-cols-2 gap-4 text-[#222223] dark:text-[#FEFEFE]">
        <div><dt class="text-sm text-gray-600 dark:text-gray-300">{{ __('form.eventName') }}</dt><dd class="font-medium">{{ $certificate->nama_kegiatan }}</dd></div>
        <div><dt class="text-sm text-gray-600 dark:text-gray-300">{{ __('form.nim') }}</dt><dd class="font-medium">{{ $certificate->nim }}</dd></div>
        @if ($certificate->nama !== '-')
          <div><dt class="text-sm text-gray-600 dark:text-gray-300">{{ __('form.name') }}</dt><dd class="font-medium">{{ $certificate->nama }}</dd></div>
        @endif
      </dl>

      <div class="mt-8">
        @include('partials.checks')
      </div>

      @if ($status === 'verified')
        <p class="mt-6 text-sm text-gray-600 dark:text-gray-300">{{ __('internal.ownerNote') }}</p>
      @endif
      <a href="{{ route('internal.create') }}" class="inline-block mt-8 px-6 py-3 bg-[#B62A2D] text-white rounded-lg font-semibold hover:bg-[#9a2426] transition-colors">{{ __('internal.again') }}</a>
    </div>
  </div>
</div>
@if ($status === 'pending')
<script>setTimeout(() => window.location.reload(), 5000);</script>
@endif
@endsection
