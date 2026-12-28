@extends('layouts.app')
@section('content')
<div class="min-h-screen pt-24 pb-0 relative overflow-hidden">
  @include('components.animated-background', ['showWatermark' => false])

  <div class="container mx-auto px-6 relative z-10">
    <div class="max-w-2xl mx-auto glass-card-strong rounded-2xl p-8 mb-16">
      <h1 class="text-2xl font-bold text-[#222223] dark:text-[#FEFEFE] mb-2">{{ __('results.title') }}</h1>
      <p role="status" class="text-3xl font-extrabold text-gray-700 dark:text-gray-300">{{ $certificate->status_text }}</p>

      @include('partials.progress')

      <dl class="mt-6 grid grid-cols-1 sm:grid-cols-2 gap-4 text-[#222223] dark:text-[#FEFEFE]">
        <div><dt class="text-sm text-gray-600 dark:text-gray-300">{{ __('form.eventName') }}</dt><dd class="font-medium break-words">{{ $certificate->nama_kegiatan }}</dd></div>
        <div><dt class="text-sm text-gray-600 dark:text-gray-300">{{ __('form.name') }}</dt><dd class="font-medium break-words">{{ $certificate->nama }}</dd></div>
      </dl>

      <p class="mt-6 text-base text-gray-700 dark:text-gray-300">{{ __('results.leaveHint') }}</p>
      <a href="{{ route('certificate.history') }}" class="inline-block mt-4 px-6 py-3 bg-[#B62A2D] text-white rounded-lg font-semibold hover:bg-[#9a2426] transition-colors">{{ __('results.openHistory') }}</a>
    </div>
  </div>
</div>
@endsection
