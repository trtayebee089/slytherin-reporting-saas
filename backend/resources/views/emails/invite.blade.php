@extends('emails.layout')

@section('preheader', "Set your password to open {$app}. The link is valid for {$expires}.")
@section('eyebrow', "You're invited")
@section('title', "Welcome to {$app}")
@section('intro')
    You've been given access to {{ $app }}, the analytics workspace for your Amazon marketplaces. Set a password to sign in.
@endsection

@section('body')
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f6f5fe;border:1px solid #e6e4f5;border-radius:12px;">
        <tr>
            <td style="padding:18px 20px 6px;font-size:12px;font-weight:600;letter-spacing:.5px;text-transform:uppercase;color:#6b6a8a;">Your access</td>
        </tr>
        <tr>
            <td style="padding:0 20px 18px;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="font-size:14px;line-height:22px;color:#3f3d63;">
                    <tr>
                        <td width="110" style="padding:4px 0;color:#6b6a8a;">Sign-in email</td>
                        <td style="padding:4px 0;font-weight:600;color:#1e1b4b;">{{ $email }}</td>
                    </tr>
                    <tr>
                        <td width="110" style="padding:4px 0;color:#6b6a8a;">Role</td>
                        <td style="padding:4px 0;font-weight:600;color:#1e1b4b;">{{ $role }}</td>
                    </tr>
                    @if ($clients)
                        <tr>
                            <td width="110" valign="top" style="padding:4px 0;color:#6b6a8a;">{{ count($clients) === 1 ? 'Client' : 'Clients' }}</td>
                            <td style="padding:4px 0;font-weight:600;color:#1e1b4b;">{{ implode(', ', $clients) }}</td>
                        </tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>
    <p style="margin:16px 0 0;font-size:14px;line-height:22px;color:#3f3d63;">
        The link is valid for <strong style="color:#1e1b4b;">{{ $expires }}</strong>. After that, ask your admin to send a new invitation.
    </p>
@endsection

@section('footer_note')
    <p style="margin:0;">Not expecting this? You can ignore this email: no account is activated until a password is set.</p>
@endsection
