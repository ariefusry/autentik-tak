{{-- The whole certificate with a labelled box around each text that was matched, and thin boxes around the rest --}}
@php
  $colors = ['name' => '#22e07a', 'event_name' => '#ff9a2e', 'organizer' => '#4db5ff', 'date' => '#ff6bdc'];
  $labelled = collect($checks)->filter(fn ($check) => !empty($check['found']));
  $used = $labelled->flatMap(fn ($check) => array_column($check['found'], 'box'));
  // The label goes under the box when it would cover another matched text
  $under = fn ($box) => $used->contains(fn ($other) => $other[1] < $box[1] && $box[1] - $other[3] < 0.05 && $other[0] < $box[2] && $other[2] > $box[0]);
  // All measures are parts of the page width, also the vertical ones
  $place = fn ($box) => sprintf('left: %.3F%%; margin-top: %.3F%%; width: %.3F%%; padding-bottom: %.3F%%;', $box[0] * 100, $box[1] * 100, ($box[2] - $box[0]) * 100, ($box[3] - $box[1]) * 100);
@endphp
<a href="{{ route('certificate.page', $certificate->id) }}" target="_blank" rel="noopener" data-no-loading class="certificate-boxes">
  <img src="{{ route('certificate.page', $certificate->id) }}" alt="{{ __('results.boxesAlt') }}" loading="lazy" />
  @foreach ($ocr_details as $item)
    @if (isset($item['box']) && !$used->contains($item['box']))
      <span class="certificate-box" style="{{ $place($item['box']) }}"></span>
    @endif
  @endforeach
  @foreach ($labelled as $check)
    @foreach ($check['found'] as $piece)
      <span class="certificate-box certificate-box-labelled{{ $under($piece['box']) ? ' label-under' : '' }}" style="{{ $place($piece['box']) }} --box: {{ $colors[$check['key']] ?? '#ffffff' }};"><b>{{ __('results.box_' . $check['key']) }}</b></span>
    @endforeach
  @endforeach
</a>
