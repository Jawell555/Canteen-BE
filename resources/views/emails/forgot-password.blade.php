<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Your Canteena Password</title>
</head>

<body
    style="margin:0;padding:24px;background-color:#FDFBF7;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#1C1917;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0"
        style="max-width:480px;margin:0 auto;background-color:#FFFFFF;border:1px solid #E7E5E4;border-radius:16px;overflow:hidden;">
        <tr>
            <td style="padding:28px 28px 20px;text-align:center;border-bottom:1px solid #F5F5F4;">
                <div style="font-size:20px;font-weight:800;color:#C2410C;letter-spacing:-0.02em;">Canteena</div>
                <div style="font-size:13px;color:#78716C;margin-top:4px;">Password Reset Confirmation</div>
            </td>
        </tr>
        <tr>
            <td style="padding:28px;">
                <p style="margin:0 0 14px;font-size:15px;line-height:1.5;">
                    Hi {{ $recipientName }},
                </p>
                <p style="margin:0 0 20px;font-size:14px;line-height:1.6;color:#44403C;">
                    We received a request to reset your Canteena account password. Click the button below to confirm and set your new password.
                </p>

                <div style="margin:0 0 22px;text-align:center;">
                    <a href="{{ $resetUrl }}"
                        style="display:inline-block;padding:13px 28px;background-color:#C2410C;color:#FFFFFF;font-size:14px;font-weight:700;text-decoration:none;border-radius:10px;">
                        Confirm &amp; Reset Password
                    </a>
                </div>

                <p style="margin:0 0 12px;font-size:12px;line-height:1.5;color:#57534E;">
                    If the button does not work, copy and paste this link into your browser:
                </p>
                <p
                    style="margin:0 0 18px;padding:10px 12px;background-color:#F5F5F4;border-radius:8px;font-size:11px;line-height:1.4;color:#44403C;word-break:break-all;">
                    <a href="{{ $resetUrl }}" style="color:#C2410C;text-decoration:underline;">{{ $resetUrl }}</a>
                </p>

                <p style="margin:0 0 8px;font-size:13px;line-height:1.5;color:#57534E;">
                    This confirmation link expires in <strong>{{ $expiresInMinutes }} minutes</strong>.
                </p>
                <p style="margin:0;font-size:12px;line-height:1.5;color:#78716C;">
                    If you did not request a password reset, you can safely ignore this email.
                </p>
            </td>
        </tr>
    </table>
</body>

</html>
