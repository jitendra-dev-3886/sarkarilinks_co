<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Welcome to SarkariLinks</title>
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
              <h2 style="margin:0 0 12px;color:#0f172a;font-size:18px;">Welcome, {{ $user->name }}!</h2>
              <p style="margin:0 0 16px;line-height:1.6;font-size:14px;color:#334155;">
                Your SarkariLinks account is ready. You can now bookmark government jobs, track exam results, admit cards, answer keys, scholarships, and use our free application tools.
              </p>
              <p style="margin:24px 0;">
                <a href="{{ url('/account') }}" style="display:inline-block;background:#ea580c;color:#ffffff;text-decoration:none;font-weight:bold;padding:12px 22px;border-radius:6px;font-size:14px;">
                  Open My Workspace &rarr;
                </a>
              </p>
              <p style="margin:0;font-size:12px;color:#64748b;line-height:1.5;">
                SarkariLinks is an independent information portal. Always verify eligibility, fees, and deadlines on the official issuing authority website before applying.
              </p>
            </td>
          </tr>
          <tr>
            <td style="background:#0f2544;padding:16px 28px;color:#cbd5e1;font-size:12px;text-align:center;">
              &copy; {{ date('Y') }} SarkariLinks. All rights reserved.
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
