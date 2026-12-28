{{-- One piece of the certificate image. $box: left, top, right and bottom as parts of the page width --}}
@php
  [$left, $top, $right, $bottom] = $box;
  // Some room around the text, so its background is visible too
  $padY = ($bottom - $top) * 0.4;
  $padX = min(0.02, $right - $left);
  [$left, $top, $right, $bottom] = [max(0, $left - $padX), max(0, $top - $padY), min(1, $right + $padX), $bottom + $padY];
  $width = max(0.001, $right - $left);
  $height = max(0.001, $bottom - $top);
@endphp
<a href="{{ route('certificate.page', $certificate->id) }}" target="_blank" rel="noopener" data-no-loading class="block w-fit max-w-full">
  <span class="certificate-crop" style="width: {{ round(max(160, 1400 * $width)) }}px; aspect-ratio: {{ round($width / $height, 4) }};">
    <img src="{{ route('certificate.page', $certificate->id) }}" alt="{{ __('results.cropAlt', ['text' => $text]) }}" loading="lazy"
         style="width: {{ round(100 / $width, 3) }}%; left: {{ round(-100 * $left / $width, 3) }}%; margin-top: {{ round(-100 * $top / $width, 3) }}%;" />
  </span>
</a>
