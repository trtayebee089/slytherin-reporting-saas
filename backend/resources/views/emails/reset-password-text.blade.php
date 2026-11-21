{!! config('app.name') !!}: reset your password

Hi{!! $name ? ' '.$name : '' !!},

We got a request to reset the password for {!! $email !!}. Choose a new one here:

{!! $ctaUrl !!}

The link expires in {!! $expires !!} and works once. Choosing a new password signs you out on every device.

Didn't ask for this? Ignore this email: your password stays the same.
