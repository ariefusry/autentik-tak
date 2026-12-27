{{-- Reasons behind a verdict, one row per check --}}
<h3 class="text-lg font-bold text-[#222223] dark:text-[#FEFEFE] mb-3">{{ __('results.checksTitle') }}</h3>
@forelse($checks as $check)
  <div class="flex items-start justify-between gap-4 py-3 border-t border-gray-200 dark:border-gray-700">
    <div>
      <p class="font-medium text-[#222223] dark:text-[#FEFEFE]">{{ __('results.check_' . $check['key']) }}</p>
      <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('results.reason_' . $check['code']) }}</p>
    </div>
    <span class="flex-shrink-0 text-sm font-semibold {{ ['pass' => 'text-green-700 dark:text-green-400', 'fail' => 'text-red-700 dark:text-red-400'][$check['status']] ?? 'text-yellow-700 dark:text-yellow-400' }}">{{ __('results.checkStatus_' . $check['status']) }}</span>
  </div>
@empty
  <p class="text-sm text-gray-600 dark:text-gray-300">{{ ['pending' => __('results.pendingDesc'), 'failed' => __('results.failedDesc')][$status] ?? __('results.checksMissing') }}</p>
@endforelse
