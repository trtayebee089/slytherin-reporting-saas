@extends('emails.layout')

@section('preheader', "Use this link within {$expires} to choose a new password.")
@section('eyebrow', 'Password reset')
@section('title', 'Reset your password')
@section('intro')
    Hi{{ $name ? ' '.$name : '' }}, we got a request to reset the password for <strong style="color:#1e1b4b;">{{ $email }}</strong>. Choose a new one with the button below.
@endsection

@section('body')
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f6f5fe;border:1px solid #e6e4f5;border-radius:12px;">
        <tr>
            <td style="padding:16px 20px;font-size:14px;line-height:22px;color:#3f3d63;">
                <strong style="color:#1e1b4b;">The link expires in {{ $expires }}</strong> and works once. Choosing a new password signs you out on every device.
            </td>
        </tr>
    </table>
@endsection

@section('footer_note')
    <p style="margin:0;">Didn't ask for this? You can ignore this email: your password stays the same.</p>
@endsection
