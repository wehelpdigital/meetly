@use('App\Support\AiCreditPack')
@use('App\Support\WebinarTime')
<x-layouts.marketing
    title="Refund Policy · LemonJuice.io"
    description="When LemonJuice.io refunds: duplicates, payments not applied, service problems, first plans and team accounts, unused webinar time or AI credits in 7 days."
    :canonical="route('refunds')"
    :schema="$schema">

    <x-marketing.legal title="Refund policy" crumb="Refunds" :updated="$updated"
        lead="LemonJuice.io plans, team accounts, webinar time, storage and AI credits are prepaid and never renew by themselves, so you are never charged by surprise. If something goes wrong with a payment, here is how we make it right."
        :toc="['basics' => 'The basics', 'eligible' => 'When we refund', 'not' => 'When we usually do not', 'how' => 'How to ask', 'paid' => 'How you get paid back', 'contact' => 'Contact']">

        <h2 id="basics">The basics</h2>
        <ul>
            <li>You pay once for one month or one year with GCash or PayPal. Nothing renews automatically. When your plan ends, your account goes back to the Free plan.</li>
            <li>Webinar time, for webinars with more people than your plan holds, is bought separately on any plan and lasts {{ WebinarTime::validityLabel() }}.</li>
            <li>AI credits pay for the AI features in the video editor and for AI meeting notes. Plans with those features come with AI credits each month, and you can buy more in packs that last {{ AiCreditPack::validityLabel() }}. Using your own AI key, or the AI app on your own computer, uses no AI credits.</li>
            <li>Team accounts, which let people you work with use your account, are bought separately on any plan for one month or one year, and do not renew by themselves either.</li>
            <li>You can try LemonJuice.io on the Free plan before you pay, for as long as you like.</li>
            <li>Payments and refunds are handled by <strong>Dragon Scale Web Company</strong> through its own admin system.</li>
        </ul>

        <h2 id="eligible">When we refund</h2>
        <ul>
            <li><strong>Duplicate payments.</strong> If you paid twice for the same thing by mistake, we refund the extra payment in full.</li>
            <li><strong>A payment that was not applied.</strong> If your money was sent but your plan, webinar time or storage never arrived, we either apply the payment or refund it, whichever you prefer.</li>
            <li><strong>The service did not work for you.</strong> If a problem on our side stopped you from using the features you paid for, and we could not fix it, we refund the unused part of your plan or team accounts.</li>
            <li><strong>Your first purchase.</strong> If LemonJuice.io turns out not to be right for you, contact us within 7 days of your first paid plan. We review each request and usually refund it, especially if you have not used much of the plan.</li>
            <li><strong>Your first team accounts.</strong> The same 7 days apply to team accounts: if they turn out not to be right for your team, contact us within 7 days of buying them for the first time. We review each request and usually refund it, especially if your team has not used much of the time.</li>
            <li><strong>Unused webinar time.</strong> Webinar time you have not used can be refunded if you ask within 7 days of buying it. If you have used some, we refund the part you have not used. Webinar time that came from credits you bought earlier follows the same 7 days, counted from the day you bought the credits.</li>
            <li><strong>Unused AI credits.</strong> AI credits you bought and have not used can be refunded if you ask within 7 days of buying them. If you have used some, we refund the part you have not used. If an AI job used your credits but did not finish because of a problem on our side, tell us and we put those credits back.</li>
            <li><strong>A feature taken away.</strong> If we remove something important from a plan you have already paid for, you can ask for a refund for the unused time.</li>
        </ul>

        <h2 id="not">When we usually do not</h2>
        <ul>
            <li>Requests made more than 7 days after paying, unless the payment was a duplicate or was never applied.</li>
            <li>Time already used on a plan or on team accounts, or webinar time or AI credits you have already used.</li>
            <li>Unused webinar time or AI credits after 7 days from buying them (they stay on your account until they expire).</li>
            <li>The AI credits that come with a plan each month. They are part of the plan, and the ones you do not use do not carry over to the next month.</li>
            <li>Charges from your own AI provider when you use your own AI key. Those are between you and that provider.</li>
            <li>Problems caused by your own internet connection, device or browser that we could not have fixed.</li>
            <li>Accounts suspended or closed for breaking our <a href="{{ route('terms') }}">terms of service</a>.</li>
            <li>A GCash payment sent to the wrong number or account. We will help where we can, but we cannot reverse transfers we did not receive.</li>
        </ul>

        <h2 id="how">How to ask</h2>
        <p>Contact us from the e-mail address on your LemonJuice.io account and include:</p>
        <ul>
            <li>the <strong>reference number</strong> of the payment (the GCash reference number or the PayPal transaction ID);</li>
            <li>the date and amount you paid;</li>
            <li>a short note on what went wrong.</li>
        </ul>
        <p>We will reply by e-mail as soon as we can. You can also check the status of a payment on your Billing page.</p>

        <h2 id="paid">How you get paid back</h2>
        <ul>
            <li>Refunds go back through the same method you paid with: to the GCash number you paid from, or to your PayPal account.</li>
            <li>We refund the amount you paid, in the currency you paid in: Philippine pesos, or US dollars for a payment made in dollars from outside the Philippines. For PayPal, any currency conversion is handled by PayPal.</li>
            <li>Once a refund is approved, the plan, team accounts, webinar time, storage or AI credits it covers are removed from your account. For a plan, your account goes back to the plan you would otherwise have. For team accounts, your members go back to their own accounts.</li>
        </ul>

        <h2 id="contact">Contact</h2>
        <p>Need a refund or have a question about a payment? E-mail <a href="mailto:{{ $supportEmail }}">{{ $supportEmail }}</a> or use our <a href="{{ route('contact') }}">contact form</a> and choose "Billing & payments".</p>
    </x-marketing.legal>
</x-layouts.marketing>
