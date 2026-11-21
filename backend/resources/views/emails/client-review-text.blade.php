@php
    $pct = fn (?float $v, int $d = 1) => $v === null ? '–' : number_format($v * 100, $d).'%';
    $chg = fn (?float $c) => $c === null ? 'no prior data' : ($c >= 0 ? '+' : '-').number_format(abs($c) * 100, 1).'%';
@endphp
{!! $typeLabel !!} · {!! $clientName !!}
{!! $periodLabel !!}

{!! $senderName !!} shared the {!! strtolower($typeLabel) !!} with you.
@if (trim($messageText) !== '')

{!! $messageText !!}
— {!! $senderName !!}
@endif
@foreach ($sections as $s)

== Amazon {!! $s['marketplace'] !!} ({!! $s['currency'] !!}) ==
Sales:  {!! number_format($s['kpis']['sales']['value'], 2) !!} {!! $s['currency'] !!} ({!! $chg($s['kpis']['sales']['change']) !!})
Units:  {!! number_format($s['kpis']['units']['value']) !!} ({!! $chg($s['kpis']['units']['change']) !!})
TACoS:  {!! $pct($s['kpis']['tacos']['value']) !!} ({!! $chg($s['kpis']['tacos']['change']) !!})
Margin: {!! $pct($s['kpis']['margin']['value']) !!} ({!! $chg($s['kpis']['margin']['change']) !!})

{!! \App\Mail\ClientReviewMail::plainText($s['narrativeHtml']) !!}
@endforeach

Changes compare with {!! $comparisonLabel !!}.
Open in {!! config('app.name') !!}: {!! $ctaUrl !!}

Questions? Reply to this email to reach {!! $senderName !!}.
