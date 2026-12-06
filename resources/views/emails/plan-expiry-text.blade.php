Hello {{ $name }},

Your Bill IQ {{ $trial ? 'free trial' : 'plan' }} for {{ $company }} ends on {{ $endsOn }} ({{ $daysLeft }} {{ $daysLeft === 1 ? 'day' : 'days' }} left).

To keep billing without a break, upgrade or renew your plan before then:
{{ $pricingUrl }}

Your data stays safe. Log in any time: {{ $loginUrl }}

Just reply to this email, or call or WhatsApp us, and we will set up your plan for you.

Bill IQ
