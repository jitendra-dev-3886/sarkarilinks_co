<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Reset Your SarkariLinks Password</title>
</head>
<body style="margin:0;padding:0;background:#f4f6f9;font-family:Arial,Helvetica,sans-serif;color:#1e293b;">
  <table width="100%" cellpadding="0" cellspacing="0" style="padding:32px 16px;">
    <tr>
      <td align="center">
        <table width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #e2e8f0;">
          <tr>
            <td style="background:#1a365d;padding:24px 28px;border-bottom:4px solid #ea580c;">
              <h1 style="margin:0;color:#ffffff;font-size:22px;letter-spacing:-0.02em;">SarkariLinks</h1>
              <p style="margin:4px 0 0;color:#fed7aa;font-size:12px;">Govt Jobs, Results &amp; Admit Cards</p>
            </td>
          </tr>
          <tr>
            <td style="padding:28px;">
              <h2 style="margin:0 0 12px;color:#0f172a;font-size:18px;">Reset your password</h2>
              <p style="margin:0 0 16px;line-height:1.6;font-size:14px;color:#334155;">
                Hello{{ !empty($name) ? ' '.$name : '' }}, we received a request to reset the password for your SarkariLinks account.
              </p>
              <p style="margin:24px 0;">
                <a href="{{ $url }}" style="display:inline-block;background:#ea580c;color:#ffffff;text-decoration:none;font-weight:bold;padding:12px 24px;border-radius:6px;font-size:14px;">
                  Reset Password &rarr;
                </a>
              </p>
              <p style="margin:0 0 12px;font-size:13px;color:#475569;line-height:1.5;">
                This password reset link will expire in <strong>60 minutes</strong>. If you did not request a password reset, you can safely ignore this email.
              </p>
              <p style="margin:20px 0 0;padding-top:14px;border-top:1px solid #e2e8f0;font-size:12px;color:#64748b;word-break:break-all;">
                If the button does not work, copy and paste this link into your browser:<br>
                <a href="{{ $url }}" style="color:#1a365d;">{{ $url }}</a>
              </p>
            </td>
          </tr>
          <tr>
            <td style="background:#0f2544;padding:16px 28px;color:#cbd5e1;font-size:12px;text-align:center;">
              &copy; {{ date('Y') }} SarkariLinks &middot; Independent Government Jobs &amp; Exam Portal
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
