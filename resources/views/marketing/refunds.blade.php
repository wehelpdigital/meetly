@use('App\Support\Plans')
<x-layouts.marketing
    title="Refund Policy · Meetly"
    description="When Meetly refunds a GCash or PayPal payment: duplicates, payments not applied, service problems, first plans and unused credits within 7 days."
    :canonical="route('refunds')"
    :schema="$schema">

    <x-marketing.legal title="Refund policy" crumb="Refunds" :updated="$updated"
        lead="Meetly plans and credits are prepaid and never renew by themselves, so you are never charged by surprise. If something goes wrong with a payment, here is how we make it right."
        :toc="['basics' => 'The basics', 'eligible' => 'When we refund', 'not' => 'When we usually do not', 'how' => 'How to ask', 'paid' => 'How you get paid back', 'contact' => 'Contact']">

        <h2 id="basics">The basics</h2>
        <ul>
            <li>You pay once for one month or one year with GCash or PayPal. Nothing renews automatically. When your plan ends, your account goes back to the Free plan.</li>
            <li>Credits for meetings and webinars of more than {{ $pricing['freePeople'] }} people are bought separately and last {{ \App\Support\Credits::validityLabel() }}.</li>
            <li>You can try Meetly on the Free plan before you pay, for as long as you like.</li>
            <li>Payments and refunds are handled by <strong>Dragon Scale Web Company</strong> through its own admin system.</li>
        </ul>

        <h2 id="eligible">When we refund</h2>
        <ul>
            <li><strong>Duplicate payments.</strong> If you paid twice for the same thing by mistake, we refund the extra payment in full.</li>
            <li><strong>A payment that was not applied.</strong> If your money was sent but your plan or credits never arrived, we either apply the payment or refund it, whichever you prefer.</li>
            <li><strong>The service did not work for you.</strong> If a problem on our side stopped you from using the features you paid for, and we could not fix it, we refund the unused part of your plan.</li>
            <li><strong>Your first purchase.</strong> If Meetly turns out not to be right for you, contact us within 7 days of your first paid plan. We review each request and usually refund it, especially if you have not used much of the plan.</li>
            <li><strong>Unused credits.</strong> Credits you have not used can be refunded if you ask within 7 days of buying them. If you have used some, we refund the ones you have not used.</li>
            <li><strong>A feature taken away.</strong> If we remove something important from a plan you have already paid for, you can ask for a refund for the unused time.</li>
        </ul>

        <h2 id="not">When we usually do not</h2>
        <ul>
            <li>Requests made more than 7 days after paying, unless the payment was a duplicate or was never applied.</li>
            <li>Time already used on a plan, or credits you have already used.</li>
            <li>Unused credits after 7 days from buying them (they stay on your account until they expire).</li>
            <li>Problems caused by your own internet connection, device or browser that we could not have fixed.</li>
            <li>Accounts suspended or closed for breaking our <a href="{{ route('terms') }}">terms of service</a>.</li>
            <li>A GCash payment sent to the wrong number or account. We will help where we can, but we cannot reverse transfers we did not receive.</li>
        </ul>

        <h2 id="how">How to ask</h2>
        <p>Contact us from the e-mail address on your Meetly account and include:</p>
        <ul>
            <li>the <strong>reference number</strong> of the payment (the GCash reference number or the PayPal transaction ID);</li>
            <li>the date and amount you paid;</li>
            <li>a short note on what went wrong.</li>
        </ul>
        <p>We will reply by e-mail as soon as we can. You can also check the status of a payment on your Billing page.</p>

        <h2 id="paid">How you get paid back</h2>
        <ul>
            <li>Refunds go back through the same method you paid with: to the GCash number you paid from, or to your PayPal account.</li>
            <li>We refund the amount you paid, in Philippine pesos. For PayPal, any currency conversion is handled by PayPal.</li>
            <li>Once a refund is approved, the plan or the credits it covers are removed from your account. For a plan, your account goes back to the plan you would otherwise have.</li>
        </ul>

        <h2 id="contact">Contact</h2>
        <p>Need a refund or have a question about a payment? E-mail <a href="mailto:{{ $supportEmail }}">{{ $supportEmail }}</a> or use our <a href="{{ route('contact') }}">contact form</a> and choose "Billing & payments".</p>
    </x-marketing.legal>
</x-layouts.marketing>
