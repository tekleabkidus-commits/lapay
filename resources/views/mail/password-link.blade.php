<!doctype html><html lang="en"><body style="font-family:system-ui,sans-serif;color:#1c2430;max-width:520px;margin:0 auto;padding:24px">
<p style="font-weight:700">{{ $company }}</p>
<p>{{ $purpose === 'INVITE' ? 'An account was made for you. Choose your password to start.' : 'Someone asked to set a new password for your account.' }}</p>
<p><a href="{{ $url }}" style="display:inline-block;background:#1f4d3a;color:#fff;padding:12px 20px;border-radius:8px;text-decoration:none">Choose password</a></p>
<p>This link works once and stops working after {{ $validFor }}.</p>
<p>{{ $purpose === 'INVITE' ? 'If you did not expect this, ignore this email.' : 'If it was not you, ignore this email. Your password stays the same.' }}</p>
</body></html>
