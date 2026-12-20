@use('App\Support\Credits')
@use('App\Support\Plans')
<x-layouts.marketing
    title="Terms of Service · Meetly"
    description="The terms for using Meetly: your account, prepaid plans and credits paid with GCash or PayPal, recordings you own and fair use. Plain language."
    :canonical="route('terms')"
    :schema="$schema">

    <x-marketing.legal title="Terms of service" crumb="Terms" :updated="$updated"
        lead="These terms are the agreement between you and us when you use Meetly. We have written them in plain language. Please read them before you sign up."
        :toc="['about' => 'About these terms', 'account' => 'Your account', 'plans' => 'Plans & payments', 'credits' => 'Credits', 'content' => 'Your recordings & content', 'rules' => 'Acceptable use', 'service' => 'Availability & changes', 'ending' => 'Closing an account', 'liability' => 'Liability', 'law' => 'Governing law', 'contact' => 'Contact']">

        <h2 id="about">About these terms</h2>
        <p>Meetly is a video meeting service operated by <strong>Dragon Scale Web Company</strong> in the Philippines ("we", "us"). By creating an account, or by joining a meeting as a guest, you agree to these terms and to our <a href="{{ route('privacy') }}">privacy policy</a>. If you use Meetly for a company, school or group, you confirm that you may accept these terms for it.</p>

        <h2 id="account">Your account</h2>
        <ul>
            <li>Give accurate details when you sign up and keep your password safe. You are responsible for what happens in your account.</li>
            <li>Accounts are for people aged 18 and over, or younger people with the permission and supervision of a parent, guardian or school.</li>
            <li>Guests can join a meeting from its link without an account. The host is responsible for who they invite.</li>
            <li>Tell us straight away if you think someone else has used your account.</li>
        </ul>

        <h2 id="plans">Plans & payments</h2>
        <ul>
            <li><strong>Free plan.</strong> You can use the Free plan for as long as you like, within its limits ({{ $plans['free']['maxParticipants'] }} people and {{ Plans::minutesLabel((int) $plans['free']['maxMeetingMinutes']) }} per meeting).</li>
            <li><strong>Paid plans are prepaid.</strong> You pay for one month or one year in Philippine pesos with GCash or PayPal, and buy credits separately when you need them. Prices are shown on our <a href="{{ route('pricing') }}">pricing page</a> before you pay.</li>
            <li><strong>Nothing renews by itself.</strong> We never charge you automatically. When a paid plan ends, your account goes back to the Free plan. You can renew from Billing at any time.</li>
            <li><strong>GCash payments.</strong> You send the amount to our GCash account and give us the reference number and receipt. Most payments are confirmed automatically; some are checked by a person. Your plan or credits start once the payment is confirmed.</li>
            <li><strong>PayPal payments</strong> are handled by PayPal under its own terms.</li>
            <li>Payments and plans are managed in Dragon Scale Web Company's own admin system. Refunds follow our <a href="{{ route('refunds') }}">refund policy</a>.</li>
            <li>We may change prices for future purchases. A change never affects a plan or credits you have already paid for.</li>
        </ul>

        <h2 id="credits">Credits</h2>
        <ul>
            <li><strong>What a credit is.</strong> Meetings and webinars with up to {{ $pricing['freePeople'] }} people never use credits. A meeting with more than {{ $pricing['freePeople'] }} people (up to {{ $pricing['maxPeople'] }}) uses credits: 1 credit = 1 person for 1 hour. A webinar with more than {{ $pricing['freePeople'] }} people (up to {{ $pricing['maxWebinarPeople'] }}) uses 1 credit for every {{ $pricing['viewersPerCredit'] }} viewers for 1 hour, while it is on the air; the people on the stage are free. Both are counted by the second, and only while more than {{ $pricing['freePeople'] }} people are in.</li>
            <li><strong>Who can buy and use them.</strong> Credits need a paid plan. If your plan ends, your credits stay until they expire, but your rooms go back to your plan's size until you renew.</li>
            <li><strong>How long they last.</strong> Credits are valid for {{ Credits::validityLabel() }} from the day you buy them. We use the credits that expire first. Expired credits can't be used or refunded.</li>
            <li><strong>Prices.</strong> The price per credit is shown on our <a href="{{ route('pricing') }}">pricing page</a> and at checkout before you pay. Credits have no cash value and can't be moved to another account.</li>
            <li><strong>Running out.</strong> The host sees the credits left during a meeting. When they reach zero, the meeting continues for a 5-minute grace period; if no more credits are added, it ends for everyone.</li>
            <li><strong>Refunds.</strong> Unused credits can be refunded if you ask within 7 days of buying them. Credits you have used can't be refunded. See our <a href="{{ route('refunds') }}">refund policy</a>.</li>
        </ul>

        <h2 id="content">Your recordings & content</h2>
        <ul>
            <li><strong>You own your content.</strong> Recordings, chat messages and files you add stay yours. You give us only the permission we need to store, process and show them to you and to the people in your meetings.</li>
            <li><strong>Recordings stay on your computer.</strong> They are made in your browser and saved in a folder you choose. Meetly does not upload them or keep a copy, so keeping them safe, and backing them up, is up to you.</li>
            <li><strong>Tell people before you record.</strong> As host, you must let participants know when a meeting is recorded and get any consent the law requires, including under the Data Privacy Act.</li>
            <li>Only upload or show music, video, logos and other material you have the right to use.</li>
            <li>Storage for your library (the pictures, videos, music, logos and slides you upload for the Studio, and files shared in your meetings) is limited by your plan. If your library goes over the limit after a plan ends, nothing is deleted, but you may not be able to add new files until you free up space or upgrade.</li>
        </ul>

        <h2 id="rules">Acceptable use</h2>
        <p>Please do not use Meetly to:</p>
        <ul>
            <li>break the law, or help someone else break it;</li>
            <li>harass, threaten, exploit or harm anyone, especially children;</li>
            <li>share content that you do not have the rights to, or that is hateful, sexually explicit without consent, or meant to deceive;</li>
            <li>send spam, scams or malware, or collect other people's data without permission;</li>
            <li>try to get around plan limits, overload our systems, or break into accounts or servers.</li>
        </ul>
        <p>If someone breaks these rules, we may remove content, end meetings, or suspend or close the account. Where we can, we will tell you why first.</p>

        <h2 id="service">Availability & changes</h2>
        <p>We work hard to keep Meetly fast and available, but we cannot promise it will never be interrupted. Meetings depend on your internet connection, device and browser. We may improve, change or remove features over time. If we make a change that takes away something important on a plan you have paid for, we will tell you, and you can ask for a refund for the unused time.</p>

        <h2 id="ending">Closing an account</h2>
        <p>You can delete your account at any time from Settings. Deleting it removes your library and the list of your recordings, so download anything you want to keep first. Recordings saved on your computer are not affected. We may suspend or close an account that breaks these terms. Unused paid time is not refunded when an account is closed for breaking these terms.</p>

        <h2 id="liability">Liability</h2>
        <p>Meetly is provided as it is. To the extent the law allows, we are not responsible for indirect losses, such as lost profits or data, and our total responsibility for any claim is limited to the amount you paid us in the 3 months before the claim. Nothing in these terms takes away rights you have under Philippine consumer law.</p>

        <h2 id="law">Governing law</h2>
        <p>These terms are governed by the laws of the Republic of the Philippines. If there is a problem, please contact us first; most issues can be solved quickly by talking to us.</p>
        <p>We may update these terms. If the changes are significant, we will let you know in the app or by e-mail before they take effect. The date at the top shows the latest version.</p>

        <h2 id="contact">Contact</h2>
        <p>Questions about these terms? E-mail <a href="mailto:{{ $supportEmail }}">{{ $supportEmail }}</a> or use our <a href="{{ route('contact') }}">contact form</a>.</p>
    </x-marketing.legal>
</x-layouts.marketing>
