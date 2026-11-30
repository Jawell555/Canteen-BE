<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Your Canteena Verification Code</title>
</head>

<body
    style="margin:0;padding:24px;background-color:#FDFBF7;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#1C1917;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0"
        style="max-width:480px;margin:0 auto;background-color:#FFFFFF;border:1px solid #E7E5E4;border-radius:16px;overflow:hidden;">
        <tr>
            <td style="padding:28px 28px 20px;text-align:center;border-bottom:1px solid #F5F5F4;">
                <div style="font-size:20px;font-weight:800;color:#C2410C;letter-spacing:-0.02em;">Canteena</div>
                <div style="font-size:13px;color:#78716C;margin-top:4px;">Account Verification Code</div>
            </td>
        </tr>
        <tr>
            <td style="padding:28px;">
                <p style="margin:0 0 14px;font-size:15px;line-height:1.5;">
                    Hi {{ $recipientName }},
                </p>
                <p style="margin:0 0 20px;font-size:14px;line-height:1.6;color:#44403C;">
                    Use the 6-digit verification code below to finish creating your Canteena account.
                </p>

                <div
                    style="margin:0 0 20px;padding:16px;background-color:#FFF7ED;border:1px solid #FED7AA;border-radius:12px;text-align:center;">
                    <span
                        style="font-size:32px;font-weight:800;letter-spacing:8px;color:#9A3412;font-variant-numeric:tabular-nums;">{{ $otp }}</span>
                </div>

                <p style="margin:0 0 8px;font-size:13px;line-height:1.5;color:#57534E;">
                    This code expires in <strong>{{ $expiresInMinutes }} minutes</strong>.
                </p>
                <p style="margin:0;font-size:12px;line-height:1.5;color:#78716C;">
                    If you did not request this code, you can safely ignore this email.
                </p>
            </td>
        </tr>
    </table>
</body>

</html>
