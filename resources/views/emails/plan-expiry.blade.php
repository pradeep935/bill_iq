<!DOCTYPE html>
<html lang="en"><body style="margin:0;background:#eef2f9;font-family:'Segoe UI',Arial,sans-serif;color:#0b1530">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:28px 12px">
 <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px">
  <tr><td style="background:#2457d6;border-radius:16px 16px 0 0;padding:26px 32px;color:#fff">
   <div style="font-size:20px;font-weight:700">Bill IQ</div>
   <h1 style="margin:16px 0 4px;font-size:24px;line-height:1.3">Your {{ $trial ? 'free trial' : 'plan' }} ends in {{ $daysLeft }} {{ $daysLeft === 1 ? 'day' : 'days' }}</h1>
   <p style="margin:0;font-size:14px;color:#cfdcff">{{ $company }} · {{ $plan }} · ends on {{ $endsOn }}</p>
  </td></tr>
  <tr><td style="background:#fff;padding:28px 32px;font-size:15px;line-height:1.6;color:#33415c">
   <p style="margin:0 0 14px">Hello {{ $name }},</p>
   <p style="margin:0 0 14px">Your Bill IQ {{ $trial ? 'free trial' : 'plan' }} ends on <strong>{{ $endsOn }}</strong>. To keep billing, stock and reports running without a break, please upgrade or renew your plan before then.</p>
   <p style="margin:22px 0"><a href="{{ $pricingUrl }}" style="display:inline-block;background:#2457d6;color:#fff;text-decoration:none;font-weight:700;padding:13px 26px;border-radius:10px">See plans and renew</a></p>
   <p style="margin:0 0 14px">Your data stays safe. You can <a href="{{ $loginUrl }}" style="color:#2457d6">log in</a> any time.</p>
   <p style="margin:0;color:#6b7a99;font-size:13px">Need help choosing a plan? Just reply to this email, or call or WhatsApp us, and we will set it up for you.</p>
  </td></tr>
  <tr><td style="background:#f7f9fd;border-radius:0 0 16px 16px;padding:14px 32px;font-size:12px;color:#8592ad">Bill IQ</td></tr>
 </table>
</td></tr></table>
</body></html>
