Welcome to {!! $app !!}

You've been given access to {!! $app !!}, the analytics workspace for your Amazon marketplaces. Set a password to sign in:

{!! $ctaUrl !!}

Sign-in email: {!! $email !!}
Role: {!! $role !!}
@if ($clients)
{!! count($clients) === 1 ? 'Client' : 'Clients' !!}: {!! implode(', ', $clients) !!}
@endif

The link is valid for {!! $expires !!}. After that, ask your admin to send a new invitation.

Not expecting this? Ignore this email: no account is activated until a password is set.
