{!! $company !!}

{{ $purpose === 'INVITE' ? 'An account was made for you. Choose your password to start:' : 'Someone asked to set a new password for your account. Open this link:' }}
{!! $url !!}

The link works once and stops working after {{ $validFor }}. If you did not expect this, ignore this email.
