{{-- Reasons behind a verdict, one row per check --}}
<h3 class="text-lg font-bold text-[#222223] dark:text-[#FEFEFE] mb-3">{{ __('results.checksTitle') }}</h3>
@forelse($checks as $check)
  @php
    $reason = collect($certificate->certificate_type === 'internal' ? ["internal.reason_{$check['key']}_{$check['code']}", "internal.reason_{$check['code']}"] : [])
        ->first(fn ($key) => Lang::has($key), 'results.reason_' . $check['code']);
  @endphp
  <div class="flex items-start justify-between gap-4 py-3 border-t border-gray-200 dark:border-gray-700">
    <div>
      <p class="font-medium text-[#222223] dark:text-[#FEFEFE]">{{ __('results.check_' . $check['key']) }}</p>
      <p class="text-sm text-gray-600 dark:text-gray-300">{{ $check['code'] === 'file_info' ? \App\Models\Certificate::fileInfoText($check) : __($reason) }}</p>
      @if(!empty($check['regions']))
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('results.suspiciousText') }} {{ collect($check['regions'])->pluck('text')->unique()->take(5)->map(fn ($text) => '"' . $text . '"')->implode(', ') }}</p>
        @if($certificate->user_id)
          <a href="{{ route('certificate.highlight', $certificate->id) }}" target="_blank" rel="noopener">
            <img src="{{ route('certificate.highlight', $certificate->id) }}" alt="{{ __('results.highlightAlt') }}" loading="lazy" class="mt-3 max-w-full rounded-lg border border-gray-300 dark:border-gray-600" />
          </a>
        @endif
      @endif
    </div>
    <span class="flex-shrink-0 text-right text-sm font-semibold {{ ['pass' => 'text-green-700 dark:text-green-400', 'fail' => 'text-red-700 dark:text-red-400'][$check['status']] ?? 'text-yellow-700 dark:text-yellow-400' }}">{{ __('results.checkStatus_' . ($check['key'] === 'tamper' ? 'tamper_' : '') . $check['status']) }}
      @if ($points = \App\Models\Certificate::checkPoints($check))
        <span class="block mt-1 font-normal text-gray-700 dark:text-gray-300">{{ __('results.checkPoints', ['points' => $points[0], 'total' => $points[1]]) }}</span>
      @endif
    </span>
  </div>
@empty
  <p class="text-sm text-gray-600 dark:text-gray-300">{{ ['pending' => __('results.pendingDesc'), 'failed' => __('results.failedDesc')][$status] ?? __('results.checksMissing') }}</p>
@endforelse
