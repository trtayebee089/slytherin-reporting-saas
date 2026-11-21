@extends('emails.layout')

@php
    $pct = fn (?float $v, int $d = 1) => $v === null ? '–' : number_format($v * 100, $d).'%';
    $symbols = ['USD' => '$', 'GBP' => '£', 'CAD' => 'CA$', 'AUD' => 'A$'];
    $money = fn (float $v, string $cur) => ($symbols[$cur] ?? $cur.' ').number_format($v, abs($v) >= 1000 ? 0 : 2);
@endphp

@section('preheader', "{$typeLabel} for {$clientName} · {$periodLabel}")
@section('eyebrow', "{$typeLabel} · {$periodLabel}")
@section('title', $clientName)
@section('intro')
    {{ $senderName }} shared the {{ strtolower($typeLabel) }} with you.
@endsection

@section('body')
    @if (trim($messageText) !== '')
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-bottom:28px;">
            <tr>
                <td width="4" style="width:4px;background-color:#4f46e5;border-radius:4px;font-size:0;line-height:0;">&nbsp;</td>
                <td style="padding:4px 0 4px 16px;font-size:15px;line-height:24px;color:#3f3d63;">
                    {!! nl2br(e($messageText)) !!}
                    <div style="margin-top:8px;font-size:13px;color:#6b6a8a;">— {{ $senderName }}</div>
                </td>
            </tr>
        </table>
    @endif

    @foreach ($sections as $s)
        @php
            $k = $s['kpis'];
            $tiles = [
                ['Sales', $money($k['sales']['value'], $s['currency']), $k['sales']['change'], false],
                ['Units', number_format($k['units']['value']), $k['units']['change'], false],
                ['TACoS', $pct($k['tacos']['value']), $k['tacos']['change'], true],
                ['Margin', $pct($k['margin']['value']), $k['margin']['change'], false],
            ];
        @endphp
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-bottom:24px;border:1px solid #e6e4f5;border-radius:14px;background-color:#ffffff;">
            <tr>
                <td style="padding:18px 20px 4px;">
                    <span style="display:inline-block;padding:3px 10px;border-radius:6px;background-color:#eef0ff;font-size:12px;font-weight:700;letter-spacing:.6px;color:#4f46e5;">{{ $s['marketplace'] }}</span>
                    <span style="padding-left:8px;font-size:13px;color:#6b6a8a;">Amazon {{ $s['marketplace'] }} · {{ $s['currency'] }}</span>
                </td>
            </tr>
            <tr>
                <td style="padding:12px 14px 4px;">
                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                        <tr>
                            @foreach ($tiles as [$label, $value, $change, $lowerIsBetter])
                                @php
                                    $flat = $change === null || abs($change) < 0.0005;
                                    $good = ! $flat && ($lowerIsBetter ? $change < 0 : $change > 0);
                                    $color = $flat ? '#6b6a8a' : ($good ? '#047857' : '#b91c1c');
                                    $bg = $flat ? '#f1f1f6' : ($good ? '#ecfdf5' : '#fef2f2');
                                @endphp
                                <td class="kpi" width="25%" valign="top" style="padding:0 6px;">
                                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f8f8fd;border-radius:10px;">
                                        <tr><td style="padding:12px 12px 2px;font-size:12px;color:#6b6a8a;">{{ $label }}</td></tr>
                                        <tr><td style="padding:0 12px;font-size:19px;line-height:26px;font-weight:700;color:#1e1b4b;white-space:nowrap;">{{ $value }}</td></tr>
                                        <tr>
                                            <td style="padding:6px 12px 12px;">
                                                <span style="display:inline-block;padding:2px 7px;border-radius:999px;background-color:{{ $bg }};font-size:11px;font-weight:600;color:{{ $color }};white-space:nowrap;">
                                                    @if ($change === null)
                                                        no prior data
                                                    @else
                                                        {{ $change >= 0 ? '▲' : '▼' }} {{ number_format(abs($change) * 100, 1) }}%
                                                    @endif
                                                </span>
                                            </td>
                                        </tr>
                                    </table>
                                </td>
                            @endforeach
                        </tr>
                    </table>
                </td>
            </tr>
            @if (trim(strip_tags($s['narrativeHtml'])) !== '')
                <tr>
                    <td class="narrative" style="padding:14px 20px 8px;font-size:14px;line-height:23px;color:#3f3d63;">
                        {!! $s['narrativeHtml'] !!}
                    </td>
                </tr>
            @endif
        </table>
    @endforeach

    <p style="margin:0;font-size:12px;line-height:18px;color:#6b6a8a;">Changes compare with {{ $comparisonLabel }}. TACoS is ad spend as a share of total sales, so lower is better.</p>
@endsection

@section('footer_note')
    <p style="margin:0;">Questions about this review? Reply to this email to reach {{ $senderName }}.</p>
@endsection
