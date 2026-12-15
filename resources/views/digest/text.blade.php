{{ $heading }}

@foreach ($sections as $section)
@if ($section['label'])
{{ $section['label'] }}

@endif
@foreach ($section['lines'] as $line)
- {{ $line['title'] }}
@if (filled($line['body']))
  {{ $line['body'] }}
@endif
  {{ $line['created_at']->translatedFormat(config('delivra.in_app.datetime_format', 'j F Y, g:i a')) }}
@if ($line['url'])
  {{ $line['url'] }}
@endif

@endforeach
@endforeach
@if ($hidden > 0)
{{ trans_choice('delivra::digest.hidden', $hidden) }}

@endif
@if ($inbox_url)
{{ __('delivra::digest.view_all') }}: {{ $inbox_url }}
@endif
