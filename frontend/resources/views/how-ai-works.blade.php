@extends('layouts.app')

@section('content')
@php
  $sample = json_decode(file_get_contents(resource_path('data/sample-certificate.json')), true);
  $steps = [
      'read' => 'RapidOCR (PP-OCRv6)',
      'match' => 'RapidFuzz',
      'search' => 'Tavily',
      'tamper' => 'OpenCV',
      'font' => 'ONNX Runtime',
      'summary' => 'gpt-oss-20b (Groq)',
  ];
  // Measured with FastAPI/evaluation on 29 December 2026
  $results = [
      'ocrFull' => __('ai.wordsRight', ['percent' => app()->getLocale() === 'id' ? '99,4' : '99.4']),
      'ocrChat' => __('ai.wordsRight', ['percent' => app()->getLocale() === 'id' ? '99,8' : '99.8']),
      'genuine' => __('ai.outOf', ['count' => 0, 'total' => 16]),
      'whiteBox' => __('ai.outOf', ['count' => 18, 'total' => 20]),
      'copied' => __('ai.outOf', ['count' => 9, 'total' => 20]),
      'sameFont' => '100%',
      'otherFont' => '10%',
  ];
@endphp
<div class="relative overflow-hidden">
@include('components.animated-background', ['showWatermark' => false])
<div class="container mx-auto px-6 pt-28 pb-16 relative z-10 max-w-5xl text-[#222223] dark:text-[#FEFEFE]">
  <h1 class="text-4xl md:text-5xl font-bold">{{ __('ai.title') }}</h1>
  <p class="mt-4 max-w-3xl text-lg leading-relaxed">{{ __('ai.intro') }}</p>

  <figure class="mt-10">
    @include('partials.certificate-boxes', $sample + ['src' => asset('assets/ai/contoh.jpg')])
    <figcaption class="mt-3">{{ __('ai.sampleCaption') }}</figcaption>
  </figure>

  <section class="mt-14" aria-labelledby="stepsTitle">
    <h2 id="stepsTitle" class="text-3xl font-bold">{{ __('ai.stepsTitle') }}</h2>
    <ol class="mt-6 glass-card-strong rounded-2xl px-6 md:px-8 divide-y divide-gray-300 dark:divide-gray-600">
      @foreach ($steps as $key => $tool)
        <li class="py-6 md:grid md:grid-cols-3 md:gap-8">
          <div>
            <h3 class="text-xl font-bold">{{ $loop->iteration }}. {{ __("ai.{$key}Title") }}</h3>
            <p class="mt-1 text-gray-700 dark:text-gray-300">{{ $tool }}</p>
          </div>
          <p class="mt-3 md:mt-0 md:col-span-2 leading-relaxed">{{ __("ai.{$key}Desc") }}</p>
        </li>
      @endforeach
    </ol>
    <p class="mt-6 max-w-3xl text-lg font-semibold leading-relaxed">{{ __('ai.rules') }}</p>
  </section>

  <figure class="mt-14">
    <h2 class="text-3xl font-bold">{{ __('ai.forgedTitle') }}</h2>
    <img src="{{ asset('assets/ai/contoh-suntingan.jpg') }}" alt="{{ __('ai.forgedAlt') }}" loading="lazy" width="1200" height="848" class="mt-6 w-full h-auto rounded-lg" />
    <figcaption class="mt-3">{{ __('ai.forgedCaption') }}</figcaption>
  </figure>

  <section class="mt-14" aria-labelledby="resultsTitle">
    <h2 id="resultsTitle" class="text-3xl font-bold">{{ __('ai.resultsTitle') }}</h2>
    <dl class="mt-6 glass-card-strong rounded-2xl px-6 md:px-8 divide-y divide-gray-300 dark:divide-gray-600">
      @foreach ($results as $key => $value)
        <div class="py-4 flex flex-col sm:flex-row sm:justify-between gap-1 sm:gap-8">
          <dt>{{ __("ai.{$key}") }}</dt>
          <dd class="font-bold sm:text-right sm:whitespace-nowrap">{{ $value }}</dd>
        </div>
      @endforeach
    </dl>
    <p class="mt-6 max-w-3xl leading-relaxed">{{ __('ai.limits') }}</p>
  </section>

  <a href="{{ auth()->check() ? url('/form') : route('login') }}" class="mt-10 inline-flex items-center justify-center px-8 py-4 bg-[#B62A2D] hover:bg-[#9a2426] text-white rounded-lg font-semibold text-lg transition-colors">{{ __('hero.ctaPrimary') }}</a>
</div>
</div>
@endsection
