<div id="progress" data-elapsed="{{ (int) $certificate->created_at->diffInSeconds(now()) }}" class="mt-6 p-6 rounded-xl border-2 border-blue-400 bg-blue-50 dark:border-blue-500 dark:bg-blue-900/30 flex items-center gap-5">
  <span aria-hidden="true" class="flex-shrink-0 w-12 h-12 rounded-full border-4 border-blue-200 border-t-blue-600 dark:border-blue-800 dark:border-t-blue-300 animate-spin"></span>
  <div>
    <p class="text-xl font-bold text-blue-900 dark:text-blue-100">{{ __('internal.reading') }}</p>
    <p class="mt-1 text-base text-blue-900 dark:text-blue-100">{{ __('internal.readingHint') }}</p>
    <p class="mt-2 text-base font-semibold text-blue-900 dark:text-blue-100">{{ __('internal.elapsed') }} <span id="elapsed" class="tabular-nums">0:00</span></p>
    <p id="slow" hidden class="mt-2 text-base text-blue-900 dark:text-blue-100">{{ __('internal.slow') }}</p>
  </div>
</div>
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

  // Ask in the background, so the page does not refresh while the check runs
  const timer = setInterval(async () => {
    const response = await fetch(window.location.href).catch(() => null);
    if (!response?.ok) return;
    const page = new DOMParser().parseFromString(await response.text(), 'text/html');
    if (page.getElementById('progress')) return;
    clearInterval(timer);
    clearInterval(clock);
    const card = page.getElementById('internalResult');
    if (card) document.getElementById('internalResult').replaceWith(card);
    // The external result page needs its own scripts, so open it once
    else window.location.reload();
  }, 4000);
</script>
