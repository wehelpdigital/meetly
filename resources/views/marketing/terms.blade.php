@use('App\Services\Meet\WebinarStage')
@use('App\Support\Plans')
@use('App\Support\WebinarTime')
@php
    $free = $plans['free'];
    $starter = $plans['starter'];
@endphp
<x-layouts.marketing
    title="Terms of Service · LemonJuice.io"
    description="The terms for using LemonJuice.io: your account, prepaid plans and webinar time paid with GCash or PayPal, recordings you own and fair use. Plain language."
    :canonical="route('terms')"
    :schema="$schema">

    <x-marketing.legal title="Terms of service" crumb="Terms" :updated="$updated"
        lead="These terms are the agreement between you and us when you use LemonJuice.io. We have written them in plain language. Please read them before you sign up."
        :toc="['about' => 'About these terms', 'account' => 'Your account', 'plans' => 'Plans & payments', 'webinar-time' => 'Webinar time', 'content' => 'Your recordings & content', 'rules' => 'Acceptable use', 'service' => 'Availability & changes', 'ending' => 'Closing an account', 'liability' => 'Liability', 'law' => 'Governing law', 'contact' => 'Contact']">

        <h2 id="about">About these terms</h2>
        <p>LemonJuice.io is a video meeting service operated by <strong>Dragon Scale Web Company</strong> in the Philippines ("we", "us"). By creating an account, or by joining a meeting as a guest, you agree to these terms and to our <a href="{{ route('privacy') }}">privacy policy</a>. If you use LemonJuice.io for a company, school or group, you confirm that you may accept these terms for it.</p>

        <h2 id="account">Your account</h2>
        <ul>
            <li>Give accurate details when you sign up and keep your password safe. You are responsible for what happens in your account.</li>
            <li>Accounts are for people aged 18 and over, or younger people with the permission and supervision of a parent, guardian or school.</li>
            <li>Guests can join a meeting from its link without an account. The host is responsible for who they invite.</li>
            <li>Tell us straight away if you think someone else has used your account.</li>
        </ul>

        <h2 id="plans">Plans & payments</h2>
        <ul>
            <li><strong>{{ $free['name'] }} plan.</strong> You can use the {{ $free['name'] }} plan for as long as you like, within its limits: {{ Plans::peopleLabel($free['maxParticipants']) }} and {{ Plans::monthlyLabel($free['monthlyMinutes']) }}. Minutes count only while you and your guest are both in. If they run out during a meeting, that meeting can still finish. Meetings, recordings and videos saved from the video editor made on {{ $free['name'] }} show a small LemonJuice.io mark; webinars that use webinar time do not.</li>
            <li><strong>{{ $starter['name'] }} plan.</strong> {{ $starter['name'] }} holds up to {{ $starter['maxParticipants'] }} people in a meeting, with no monthly limit and no LemonJuice.io mark. Live streaming to other platforms, products on screen and pre-recorded webinars are on {{ $starter['name'] }} only; everything else is on both plans.</li>
            <li><strong>Accounts made before December 22, 2026</strong> keep the earlier {{ $free['name'] }} plan limits (3 people in a meeting, no monthly limit) until January 5, 2027.</li>
            <li><strong>Length of a meeting.</strong> We set no time limit on a meeting, but a room that is left open closes after {{ Plans::minutesLabel($free['maxMeetingMinutes']) }}. A webinar can run for up to {{ Plans::minutesLabel($webinar['maxSessionMinutes']) }}.</li>
            <li><strong>Paid plans are prepaid.</strong> You pay for one month or one year in Philippine pesos with GCash, a bank transfer or PayPal (from outside the Philippines, in US dollars with PayPal), and buy webinar time and extra storage separately when you need them. Prices are shown on our <a href="{{ route('pricing') }}">pricing page</a> before you pay.</li>
            <li><strong>Nothing renews by itself.</strong> We never charge you automatically. When a paid plan ends, your account goes back to the {{ $free['name'] }} plan. You can renew from Billing at any time.</li>
            <li><strong>GCash payments.</strong> You send the amount to our GCash account and give us the reference number and receipt. Most payments are confirmed automatically; some are checked by a person. Your plan, webinar time or storage starts once the payment is confirmed.</li>
            <li><strong>PayPal payments</strong> are handled by PayPal under its own terms.</li>
            @if ($storagePacks)
                <li><strong>Extra storage.</strong> A storage pack ({{ collect($storagePacks)->map(fn ($pack) => $pack['label'] . ' for ' . \App\Support\Currency::price($pack))->implode(', ') }}) adds room to your library for {{ collect($storagePacks)->first()['days'] }} days, on any plan. It does not renew by itself.</li>
            @endif
            <li>Payments and plans are managed in Dragon Scale Web Company's own admin system. Refunds follow our <a href="{{ route('refunds') }}">refund policy</a>.</li>
            <li>We may change prices for future purchases. A change never affects a plan, webinar time or storage you have already paid for.</li>
        </ul>

        <h2 id="webinar-time">Webinar time</h2>
        <ul>
            <li><strong>What it is.</strong> Webinar time lets you run a webinar for more people than your plan holds, up to {{ $webinar['maxPeople'] }}, the stage included. Up to {{ WebinarStage::SEATS }} people at a time are on the stage and can talk. It is sold in packs: {{ WebinarTime::offer() }}, whatever the size of the audience.</li>
            <li><strong>When it counts.</strong> By the minute, and only while you are on air with more people in than your plan holds. Practising off air, and webinars with no more people than your plan holds, use none. Live streaming to other platforms uses none.</li>
            <li><strong>Who can buy and use it.</strong> Anyone with an account, on any plan. If your plan ends, your webinar time stays until it expires.</li>
            <li><strong>How long it lasts.</strong> Webinar time is valid for {{ WebinarTime::validityLabel() }} from the day you buy it. We use the time that ends first. Expired time can't be used or refunded.</li>
            <li><strong>Prices.</strong> The price is shown on our <a href="{{ route('pricing') }}">pricing page</a> and at checkout before you pay. Webinar time has no cash value and can't be moved to another account.</li>
            <li><strong>Running out.</strong> The host sees the time left during a webinar. When it reaches zero, the webinar continues for a 5-minute grace period; if no more time is added, it ends for everyone.</li>
            <li><strong>Refunds.</strong> Unused webinar time can be refunded if you ask within 7 days of buying it. Time you have used can't be refunded. See our <a href="{{ route('refunds') }}">refund policy</a>.</li>
            <li><strong>Earlier credits.</strong> LemonJuice.io used to sell credits for webinars. Credits that were unused when we stopped were turned into webinar time of the same value (1 credit = {{ WebinarTime::MINUTES_PER_OLD_CREDIT }} minutes).</li>
        </ul>

        <h2 id="content">Your recordings & content</h2>
        <ul>
            <li><strong>You own your content.</strong> Recordings, chat messages and files you add stay yours. You give us only the permission we need to store, process and show them to you and to the people in your meetings.</li>
            <li><strong>Recordings stay on your computer.</strong> They are made in your browser and saved in a folder you choose. LemonJuice.io does not upload them to its servers or keep a copy, so keeping them safe, and backing them up, is up to you. If you connect your own Google Drive or Dropbox, your browser also sends a copy there; that copy follows Google's or Dropbox's terms.</li>
            <li><strong>Tell people before you record.</strong> As host, you must let participants know when a meeting is recorded and get any consent the law requires, including under the Data Privacy Act.</li>
            <li>Only upload or show music, video, logos and other material you have the right to use.</li>
            <li>Storage for your library (the pictures, videos, music, logos and slides you upload for the Studio, and files shared in your meetings) is limited by your plan. If your library goes over the limit after a plan ends, nothing is deleted, but you may not be able to add new files until you free up space or add more.</li>
        </ul>

        <h2 id="rules">Acceptable use</h2>
        <p>Please do not use LemonJuice.io to:</p>
        <ul>
            <li>break the law, or help someone else break it;</li>
            <li>harass, threaten, exploit or harm anyone, especially children;</li>
            <li>share content that you do not have the rights to, or that is hateful, sexually explicit without consent, or meant to deceive;</li>
            <li>send spam, scams or malware, or collect other people's data without permission;</li>
            <li>try to get around plan limits, overload our systems, or break into accounts or servers.</li>
        </ul>
        <p>If someone breaks these rules, we may remove content, end meetings, or suspend or close the account. Where we can, we will tell you why first.</p>

        <h2 id="service">Availability & changes</h2>
        <p>We work hard to keep LemonJuice.io fast and available, but we cannot promise it will never be interrupted. Meetings depend on your internet connection, device and browser. We may improve, change or remove features over time. If we make a change that takes away something important on a plan you have paid for, we will tell you, and you can ask for a refund for the unused time.</p>

        <h2 id="ending">Closing an account</h2>
        <p>You can delete your account at any time from Settings. Deleting it removes your library and the list of your recordings, so download anything you want to keep first. Recordings saved on your computer are not affected. We may suspend or close an account that breaks these terms. Unused paid time is not refunded when an account is closed for breaking these terms.</p>

        <h2 id="liability">Liability</h2>
        <p>LemonJuice.io is provided as it is. To the extent the law allows, we are not responsible for indirect losses, such as lost profits or data, and our total responsibility for any claim is limited to the amount you paid us in the 3 months before the claim. Nothing in these terms takes away rights you have under Philippine consumer law.</p>

        <h2 id="law">Governing law</h2>
        <p>These terms are governed by the laws of the Republic of the Philippines. If there is a problem, please contact us first; most issues can be solved quickly by talking to us.</p>
        <p>We may update these terms. If the changes are significant, we will let you know in the app or by e-mail before they take effect. The date at the top shows the latest version.</p>

        <h2 id="contact">Contact</h2>
        <p>Questions about these terms? E-mail <a href="mailto:{{ $supportEmail }}">{{ $supportEmail }}</a> or use our <a href="{{ route('contact') }}">contact form</a>.</p>
    </x-marketing.legal>
</x-layouts.marketing>
