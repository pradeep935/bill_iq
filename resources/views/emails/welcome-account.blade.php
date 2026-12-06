<!DOCTYPE html>
<html lang="en"><body style="margin:0;background:#f4f7fc;font-family:Arial,Helvetica,sans-serif;color:#0b1530">
<div style="max-width:560px;margin:0 auto;padding:24px">
 <div style="background:#fff;border-radius:14px;padding:28px">
  <h1 style="font-size:22px;margin:0 0 12px">Welcome to Bill IQ, {{ $name }}</h1>
  <p style="line-height:1.55;margin:0 0 18px">Your account is ready. Open the link below and log in with these details.</p>
  <p style="margin:0 0 18px"><a href="{{ $loginUrl }}" style="display:inline-block;background:#2457d6;color:#fff;text-decoration:none;font-weight:bold;padding:12px 22px;border-radius:10px">Log in to Bill IQ</a></p>
  <table style="width:100%;border-collapse:collapse;background:#f4f7fc;border-radius:10px">
   <tr><td style="padding:10px 14px;color:#52617a">Login page</td><td style="padding:10px 14px"><a href="{{ $loginUrl }}" style="color:#2457d6">{{ $loginUrl }}</a></td></tr>
   <tr><td style="padding:10px 14px;color:#52617a">Email</td><td style="padding:10px 14px"><strong>{{ $email }}</strong></td></tr>
   <tr><td style="padding:10px 14px;color:#52617a">Password</td><td style="padding:10px 14px"><strong style="font-family:Consolas,Menlo,monospace;letter-spacing:.5px">{{ $password }}</strong></td></tr>
  </table>
  <p style="line-height:1.55;margin:18px 0 6px"><strong>First steps</strong></p>
  <ol style="line-height:1.7;margin:0 0 18px;padding-left:20px">
   <li>Log in and open <em>Settings</em>. Fill your business name and state.</li>
   <li>Add your items, then add your first stock.</li>
   <li>Make your first bill from <em>POS Billing</em>.</li>
  </ol>
  <p style="line-height:1.55;margin:0 0 14px">Need help? Reply to this email or WhatsApp us on +91 95683 36843.</p>
  <p style="line-height:1.55;color:#52617a;font-size:13px;margin:0">Keep this email private because it holds your password. If you did not ask for this account, you can ignore this email.</p>
 </div>
</div>
</body></html>
