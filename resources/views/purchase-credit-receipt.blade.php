<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>BillIQ AI credit receipt</title>
    <style>body{font:16px/1.6 system-ui;max-width:38rem;margin:6vh auto;padding:20px;color:#102844;overflow-wrap:anywhere}strong{font-size:2rem}dt{color:#50647c}dd{margin:0 0 12px}@media print{button{display:none}}</style>
</head>
<body>
    <h1>BillIQ AI credits</h1>
    <strong>₹{{ number_format($payment->paise/100, 2) }}</strong>
    <p>{{ $payment->credits }} credits · UPI · {{ $payment->status }}</p>
    <dl>
        <dt>Business</dt><dd>{{ $payment->business_id }}</dd>
        <dt>Receipt</dt><dd>{{ $payment->id }}</dd>
        <dt>Verified transaction</dt><dd>{{ $payment->transaction_id }}</dd>
        <dt>Credited on</dt><dd>{{ $paid->created_at }}</dd>
        @if ($payment->refund_id)<dt>Refund</dt><dd>{{ $payment->refund_id }}</dd>@endif
    </dl>
    <button onclick="window.print()">Print receipt</button>
</body>
</html>
