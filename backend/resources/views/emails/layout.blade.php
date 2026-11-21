{{--
    Shared HTML email shell. Table layout and inline styles only, because Gmail, Outlook and Apple
    Mail ignore most <style> rules. No images: the logo and chart art are built from table cells, so
    they show up even when a mail client blocks images.

    Sections: preheader (inbox preview text), eyebrow (small label above the title), title,
    intro (paragraph under the title), cta (button; set $ctaUrl / $ctaLabel), body, footer_note.
--}}
@php
    $app = config('app.name', 'ZONALYTICS');
    $site = rtrim((string) config('zonalytics.frontend_url'), '/');
    $c = [
        'bg' => '#f3f2fb', 'card' => '#fbfbff', 'ink' => '#1e1b4b', 'text' => '#3f3d63',
        'muted' => '#6b6a8a', 'line' => '#e6e4f5', 'brand' => '#4f46e5', 'brandSoft' => '#eef0ff',
    ];
    $font = "'Inter', 'Segoe UI', Roboto, Helvetica, Arial, sans-serif";
@endphp
<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="x-apple-disable-message-reformatting">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>@yield('title')</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body { margin: 0; padding: 0; width: 100% !important; -webkit-text-size-adjust: 100%; }
        a { color: {{ $c['brand'] }}; }
        .narrative p { margin: 0 0 12px; }
        .narrative ul, .narrative ol { margin: 0 0 12px; padding-left: 20px; }
        .narrative li { margin: 0 0 6px; }
        .narrative h1, .narrative h2, .narrative h3, .narrative h4 { color: {{ $c['ink'] }}; font-size: 15px; margin: 16px 0 8px; }
        @media only screen and (max-width: 620px) {
            .container { width: 100% !important; }
            .px { padding-left: 24px !important; padding-right: 24px !important; }
            .title { font-size: 26px !important; line-height: 34px !important; }
            .tagline { display: none !important; }
            .kpi { display: block !important; width: 100% !important; padding: 0 0 10px !important; }
        }
    </style>
</head>
<body style="margin:0;padding:0;background-color:{{ $c['bg'] }};">
    {{-- Inbox preview text; the spacer keeps clients from padding it with body copy --}}
    <div style="display:none;max-height:0;overflow:hidden;mso-hide:all;font-size:1px;line-height:1px;color:{{ $c['bg'] }};">
        @yield('preheader')&#8199;&#65279;&#847;&#8199;&#65279;&#847;&#8199;&#65279;&#847;&#8199;&#65279;&#847;&#8199;&#65279;&#847;&#8199;&#65279;&#847;
    </div>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:{{ $c['bg'] }};">
        <tr>
            <td align="center" style="padding:32px 12px;">
                <table role="presentation" class="container" width="600" cellpadding="0" cellspacing="0" border="0" style="width:600px;max-width:600px;background-color:{{ $c['card'] }};border-radius:16px;overflow:hidden;border:1px solid {{ $c['line'] }};">

                    {{-- Header: logo mark + wordmark, tagline on the right --}}
                    <tr>
                        <td class="px" style="padding:28px 40px 0;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    <td valign="middle">
                                        <a href="{{ $site }}" style="text-decoration:none;">
                                            <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                                                <tr>
                                                    <td valign="middle" width="34" height="34" style="width:34px;height:34px;background-color:{{ $c['brand'] }};border-radius:9px;">
                                                        <table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" style="margin:0 auto;">
                                                            <tr>
                                                                <td valign="bottom" style="padding:0 1.5px;"><div style="width:4px;height:9px;background-color:#ffffff;opacity:.55;border-radius:1px;font-size:0;line-height:0;">&nbsp;</div></td>
                                                                <td valign="bottom" style="padding:0 1.5px;"><div style="width:4px;height:14px;background-color:#ffffff;opacity:.8;border-radius:1px;font-size:0;line-height:0;">&nbsp;</div></td>
                                                                <td valign="bottom" style="padding:0 1.5px;"><div style="width:4px;height:19px;background-color:#ffffff;border-radius:1px;font-size:0;line-height:0;">&nbsp;</div></td>
                                                            </tr>
                                                        </table>
                                                    </td>
                                                    <td valign="middle" style="padding-left:10px;font-family:{!! $font !!};font-size:17px;font-weight:800;letter-spacing:1.5px;color:{{ $c['brand'] }};">{{ $app }}</td>
                                                </tr>
                                            </table>
                                        </a>
                                    </td>
                                    <td class="tagline" align="right" valign="middle" style="font-family:{!! $font !!};font-size:13px;font-weight:600;color:{{ $c['brand'] }};">
                                        Amazon growth, measured.
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    {{-- Hero --}}
                    <tr>
                        <td class="px" align="center" style="padding:44px 56px 8px;">
                            @hasSection('eyebrow')
                                <div style="display:inline-block;margin-bottom:16px;padding:5px 12px;border-radius:999px;background-color:{{ $c['brandSoft'] }};font-family:{!! $font !!};font-size:12px;font-weight:600;letter-spacing:.4px;color:{{ $c['brand'] }};">
                                    @yield('eyebrow')
                                </div>
                            @endif
                            <h1 class="title" style="margin:0;font-family:{!! $font !!};font-size:30px;line-height:38px;font-weight:800;color:{{ $c['ink'] }};letter-spacing:-.3px;">
                                @yield('title')
                            </h1>
                            @hasSection('intro')
                                <p style="margin:16px 0 0;font-family:{!! $font !!};font-size:16px;line-height:25px;color:{{ $c['text'] }};">
                                    @yield('intro')
                                </p>
                            @endif
                        </td>
                    </tr>

                    @isset($ctaUrl)
                        <tr>
                            <td align="center" style="padding:28px 40px 4px;">
                                <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                                    <tr>
                                        <td align="center" bgcolor="{{ $c['brand'] }}" style="border-radius:10px;background-color:{{ $c['brand'] }};box-shadow:0 6px 16px rgba(79,70,229,.28);">
                                            <a href="{{ $ctaUrl }}" target="_blank" style="display:inline-block;padding:14px 30px;font-family:{!! $font !!};font-size:15px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:10px;">
                                                {{ $ctaLabel }} &rarr;
                                            </a>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                    @endisset

                    @hasSection('body')
                        <tr>
                            <td class="px" style="padding:28px 40px 0;font-family:{!! $font !!};font-size:15px;line-height:24px;color:{{ $c['text'] }};">
                                @yield('body')
                            </td>
                        </tr>
                    @endif

                    {{-- Illustration: rising bars with a trend line, echoing the logo --}}
                    <tr>
                        <td class="px" align="center" style="padding:36px 40px 0;">
                            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 auto;">
                                <tr>
                                    @foreach ([[28, '#c7c9fb'], [44, '#b4b6fa'], [36, '#c7c9fb'], [60, '#9a9cf6'], [52, '#8b8df3'], [78, '#6f6cec'], [70, '#6f6cec'], [96, $c['brand']]] as [$h, $color])
                                        <td valign="bottom" style="padding:0 5px;">
                                            <div style="width:26px;height:{{ $h }}px;background-color:{{ $color }};border-radius:6px 6px 2px 2px;font-size:0;line-height:0;">&nbsp;</div>
                                        </td>
                                    @endforeach
                                </tr>
                            </table>
                            <div style="width:100%;max-width:340px;height:1px;margin:0 auto;background-color:{{ $c['line'] }};font-size:0;line-height:0;">&nbsp;</div>
                        </td>
                    </tr>

                    {{-- Fallback link, sign-off --}}
                    <tr>
                        <td class="px" style="padding:28px 40px 32px;font-family:{!! $font !!};font-size:13px;line-height:20px;color:{{ $c['muted'] }};">
                            @isset($ctaUrl)
                                <p style="margin:0 0 14px;">Button not working? Paste this link into your browser:<br>
                                    <a href="{{ $ctaUrl }}" style="color:{{ $c['brand'] }};word-break:break-all;">{{ $ctaUrl }}</a>
                                </p>
                            @endisset
                            @yield('footer_note')
                        </td>
                    </tr>
                </table>

                {{-- Footer outside the card --}}
                <table role="presentation" class="container" width="600" cellpadding="0" cellspacing="0" border="0" style="width:600px;max-width:600px;">
                    <tr>
                        <td align="center" style="padding:22px 24px 0;font-family:{!! $font !!};font-size:12px;line-height:18px;color:{{ $c['muted'] }};">
                            Sent by <a href="{{ $site }}" style="color:{{ $c['muted'] }};font-weight:600;text-decoration:none;">{{ $app }}</a> · Amazon marketplace analytics<br>
                            This is an automated message from your {{ $app }} workspace.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
