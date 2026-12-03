<!DOCTYPE html>
<html>
<head><meta charset="utf-8"></head>
<body style="font-family: Arial, sans-serif; background: #F7F8FA; padding: 24px; color: #1F2933;">
    <div style="max-width: 480px; margin: 0 auto; background: #FFFFFF; border-radius: 8px; padding: 24px; border: 1px solid #E2E8F0;">
        <div style="height: 36px; width: 36px; border-radius: 8px; background: #17324D; color: #D9A441; display: flex; align-items: center; justify-content: center; font-weight: bold; margin-bottom: 16px;">K</div>
        <h2 style="margin: 0 0 12px; font-size: 18px;">You're the Kats Agencies Admin</h2>
        <p style="font-size: 14px; line-height: 1.6; color: #52514E;">
            An administrator account has been set up for you on Kats Agencies.
        </p>
        <p style="font-size: 14px; line-height: 1.6; color: #52514E;">
            <strong>Email:</strong> {{ $email }}<br>
            <strong>Temporary password:</strong> {{ $temporaryPassword }}
        </p>
        <p style="font-size: 14px; line-height: 1.6; color: #52514E;">
            This password is shared and temporary — the moment you log in, you'll be asked to set your own before you
            can reach anything else.
        </p>
        <p style="margin: 20px 0;">
            <a href="{{ route('login') }}" style="display: inline-block; background: #17324D; color: #FFFFFF; text-decoration: none; padding: 10px 18px; border-radius: 6px; font-size: 14px;">
                Log in
            </a>
        </p>
        <p style="margin-top: 24px; font-size: 12px; color: #64748B;">Kats Agencies — Property &amp; Tenancy Management</p>
    </div>
</body>
</html>
