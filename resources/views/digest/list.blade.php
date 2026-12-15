{{-- Inline styles and tables: mail clients drop the rest. word-break: some mail themes set break-all, which cuts Arabic words. --}}
<?php
    $start = $rtl ? 'right' : 'left';
    $end   = $rtl ? 'left' : 'right';
    $dir   = $rtl ? 'rtl' : 'ltr';
?>
<div dir="{{ $dir }}" style="text-align:{{ $start }};">
@foreach ($sections as $section)
@if ($section['label'])
<div style="margin:{{ $loop->first ? '22px' : '28px' }} 0 10px;font-size:15px;font-weight:700;line-height:22px;color:#374151;">{{ $section['label'] }} <span style="font-weight:400;color:#6B7280;">({{ count($section['lines']) }})</span></div>
@endif
<table dir="{{ $dir }}" width="100%" cellpadding="0" cellspacing="0" role="presentation" bgcolor="#F5F6F8" style="width:100%;border-collapse:separate;background-color:#F5F6F8;border-radius:12px;">
<tr><td style="padding:2px 16px;">
<table dir="{{ $dir }}" width="100%" cellpadding="0" cellspacing="0" role="presentation" style="width:100%;">
@foreach ($section['lines'] as $line)
<?php $border = $loop->first ? '' : 'border-top:1px solid #E1E4E9;'; ?>
<tr>
<td align="{{ $start }}" valign="top" style="padding:14px 0;{{ $border }}text-align:{{ $start }};word-break:normal;overflow-wrap:anywhere;">
<div style="font-size:16px;font-weight:600;line-height:24px;color:#1F2937;">
@if ($line['url'])
<a href="{{ $line['url'] }}" style="color:{{ $color }};text-decoration:none;word-break:normal;">{!! nl2br(e($line['title'])) !!}</a>
@else
{!! nl2br(e($line['title'])) !!}
@endif
</div>
@if (filled($line['body']))
<div style="margin-top:2px;font-size:14px;font-weight:400;line-height:22px;color:#4B5563;">{!! nl2br(e($line['body'])) !!}</div>
@endif
</td>
<td align="{{ $end }}" valign="top" style="padding:14px 0;padding-{{ $start }}:16px;{{ $border }}text-align:{{ $end }};white-space:nowrap;word-break:normal;font-size:13px;line-height:24px;color:#6B7280;">{{ $line['when'] }}</td>
</tr>
@endforeach
</table>
</td></tr>
</table>
@endforeach
@if ($hidden > 0)
<div style="margin:14px 0 0;font-size:14px;line-height:22px;color:#4B5563;">{{ trans_choice('delivra::digest.hidden', $hidden) }}</div>
@endif
</div>
