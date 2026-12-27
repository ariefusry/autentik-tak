@extends('layouts.app')
@section('content')
@php $field = 'w-full px-4 py-3 rounded-lg glass-input focus:ring-2 focus:ring-[#B62A2D] focus:border-transparent transition-all'; @endphp
<div class="min-h-screen pt-24 pb-0 relative overflow-hidden">
  @include('components.animated-background', ['showWatermark' => false])

  <div class="container mx-auto px-6 relative z-10">
    <div class="max-w-2xl mx-auto mb-8">
      <h1 class="text-4xl font-bold text-[#222223] dark:text-[#FEFEFE] mb-4">{{ __('internal.title') }}</h1>
      <p class="text-lg text-gray-700 dark:text-gray-300">{{ __('internal.subtitle') }}</p>
    </div>

    <div class="max-w-2xl mx-auto glass-card-strong rounded-2xl p-8 mb-16">
      @if ($errors->any())
        <ul role="alert" class="mb-6 p-4 bg-red-100 dark:bg-red-900/30 border border-red-400 dark:border-red-600 rounded-xl text-sm text-red-700 dark:text-red-300">
          @foreach ($errors->all() as $error)
            <li>{{ $error }}</li>
          @endforeach
        </ul>
      @endif

      @if ($attendance = session('attendance'))
        <div role="status" class="mb-6 p-4 rounded-xl border {{ $attendance['present'] ? 'bg-green-100 border-green-400 text-green-800 dark:bg-green-900/30 dark:border-green-600 dark:text-green-300' : 'bg-yellow-100 border-yellow-400 text-yellow-800 dark:bg-yellow-900/30 dark:border-yellow-600 dark:text-yellow-300' }}">
          <p class="text-xl font-bold">{{ __($attendance['present'] ? 'internal.present' : 'internal.notPresent') }}</p>
          <p class="mt-1 text-sm">{{ __('form.nim') }}: {{ $attendance['nim'] }}<br>{{ __('form.eventName') }}: {{ $attendance['event'] }}</p>
          <p class="mt-2 text-sm">{{ __($attendance['present'] ? 'internal.presentNote' : 'results.reason_attendance_not_found') }}</p>
        </div>
        @include('partials.earlier-checks')
      @endif

      <form method="POST" action="{{ route('internal.store') }}" enctype="multipart/form-data" class="space-y-6" id="internalForm">
        @csrf
        <div>
          <label for="event_id" class="block text-sm font-semibold text-gray-700 dark:text-gray-300 mb-2">{{ __('form.eventName') }}</label>
          <select name="event_id" id="event_id" required class="{{ $field }}">
            <option value="">{{ __('form.selectEvent') }}</option>
            @foreach ($events as $event)
              @php $day = $event->event_date ?? $event->start_date; @endphp
              <option value="{{ $event->id }}" @selected(old('event_id') == $event->id)>{{ $event->event_name }}{{ $day ? ' (' . $day->format('d-m-Y') . ')' : '' }}</option>
            @endforeach
          </select>
        </div>
        <div>
          <label for="nim" class="block text-sm font-semibold text-gray-700 dark:text-gray-300 mb-2">{{ __('form.nim') }}</label>
          <input type="text" name="nim" id="nim" value="{{ old('nim') }}" inputmode="numeric" maxlength="50" required class="{{ $field }}" />
        </div>
        <div>
          <label for="berkas" class="block text-sm font-semibold text-gray-700 dark:text-gray-300 mb-2">{{ __('internal.file') }}</label>
          <input type="file" name="berkas" id="berkas" accept=".jpg,.jpeg,.png,.pdf" class="{{ $field }}" />
          <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('internal.fileHint') }}</p>
        </div>
        <button type="submit" class="w-full px-6 py-3 bg-[#B62A2D] text-white rounded-lg font-semibold hover:bg-[#9a2426] transition-colors disabled:opacity-60">{{ __('internal.submit') }}</button>
        @guest
          <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('internal.guestPrivacy') }}</p>
        @endguest
      </form>
    </div>
  </div>
</div>
<script>
  document.getElementById('internalForm').addEventListener('submit', (event) => {
    event.target.querySelector('button[type="submit"]').disabled = true;
  });
</script>
@endsection
