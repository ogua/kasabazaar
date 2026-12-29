<?php

/*
|--------------------------------------------------------------------------
| Public website (kasarose.com)
|--------------------------------------------------------------------------
|
| The KASAROSE LOGISTICS public site, served by this app from
| resources/views/site since October 2026. It was ported from the
| plain-PHP "KasaRose Website" repo (includes/config.php), which is no
| longer deployed. Company names and sister-company URLs still come from
| config/group.php — only the site's own contact details and copy data
| live here.
|
| The published phone numbers, support email and address are mirrored in
| the other group repos and on the letterheads — see "Group of Companies"
| in CLAUDE.md before changing any of them.
|
*/

return [

    'contact' => [
        // Each number has a display form and a dialable `_tel` form — keep the pair in step.
        'phone_us_1' => '+1 (574) 440-7460',
        'phone_us_1_tel' => '+15744407460',
        'phone_us_2' => '+1 (773) 970-0129',
        'phone_us_2_tel' => '+17739700129',
        'phone_gh_1' => '+233 54 517 0568',
        'phone_gh_1_tel' => '+233545170568',
        'phone_gh_2' => '+233 50 972 5081',
        'phone_gh_2_tel' => '+233509725081',
        'email_support' => 'support@kasarose.com',
        'regions' => 'United States &bull; Ghana',
        'address_gh' => 'Adako Jachie, Ejisu, Kumasi',
        // The US warehouse's street address, shown on the contact page and pinned on its US map. If it is
        // ever cleared the page lists the states we collect from and maps that region without a pin.
        'address_us' => env('WEBSITE_US_ADDRESS') ?: '55 S State Ave, Indianapolis, IN 46201',
        'map_embed_us_region' => 'https://maps.google.com/maps?ll=40.2,-85.6&z=5&output=embed',
        'map_embed' => 'https://www.google.com/maps/embed?pb=!1m14!1m8!1m3!1d3962.377613898537!2d-1.510474!3d6.723694!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0xfdbeac7c67646f1%3A0x7f50d40c195153d1!2sAdako%20Jachie%20Rd%2C%20Ejisu%2C%20Ghana!5e0!3m2!1sen!2sus!4v1737047181287!5m2!1sen!2sus',
    ],

    'staff_mail_url' => 'https://mail.hostinger.com',

    /*
    | The photo on the tracking page's "Get live support" card, relative to public/site.
    | 1200x675; the agent stands right of centre, so the card crops towards her (extras.css).
    */
    'support_image' => 'images/support/support-agent.jpg',

    /*
    | The KASAROSE customer app. The Android link is the Play testing opt-in page;
    | set MOBILE_APP_ANDROID_URL to the public store listing once it is in production.
    */
    'mobile_app' => [
        'android_url' => env('MOBILE_APP_ANDROID_URL', 'https://play.google.com/apps/testing/com.kasarose.clientapp'),
        'ios_url' => env('MOBILE_APP_IOS_URL', 'https://apps.apple.com/us/app/kasarose/id6807400170'),
        'ios_app_id' => env('MOBILE_APP_IOS_ID', '6807400170'),

        // App Links / Universal Links: tracking links on kasarose.com open in the app
        // when it is installed. Served at /.well-known/assetlinks.json and
        // /.well-known/apple-app-site-association; nothing is published until the
        // fingerprints / team id are set.
        'package' => env('MOBILE_APP_PACKAGE', 'com.kasarose.clientapp'),
        // Comma-separated SHA-256 signing-cert fingerprints: the EAS upload key AND the
        // Play App Signing key (Play Console > App integrity).
        'android_sha256' => array_values(array_filter(array_map('trim', explode(',', (string) env('MOBILE_APP_ANDROID_SHA256', ''))))),
        'ios_team_id' => env('MOBILE_APP_IOS_TEAM_ID'),
        'ios_bundle_id' => env('MOBILE_APP_IOS_BUNDLE_ID', 'com.kasarose.clientapp'),
    ],

    /*
    | Every inbox that receives a copy of a website form submission (contact, quote,
    | feedback). Submissions are also stored as Contact Messages / Customer Feedback.
    */
    'form_recipients' => array_values(array_filter(array_map('trim', explode(',', (string) (env('WEBSITE_FORM_RECIPIENTS') ?: 'kasabazaar109@gmail.com,support@kasarose.com,support@kasabazaar.com'))))),

    /*
    | Wording that marks a website enquiry as a sales pitch rather than a customer. A match
    | holds the message under "Suspected spam" in the admin instead of emailing it to the
    | team (App\Services\EnquirySpamFilter). Lower case, matched as whole words; leave out
    | anything a customer might write about a shipment.
    */
    'spam_phrases' => [
        'google ads', 'facebook ads', 'meta ads', 'social media ads', 'online advertising',
        'local seo', 'seo services', 'seo expert', 'seo agency', 'search engine optimization', 'ai search optimization',
        'online visibility', 'online marketing', 'digital marketing', 'first page of google', 'rank on google', 'backlinks', 'guest post',
        'facebook promotion', 'instagram promotion', 'linkedin promotion', 'twitter promotion',
        'website design', 'website redesign', 'web design', 'website development', 'web development', 'explainer video', 'video to explain what you do',
        'million messages', 'commercial offers', 'unsubscribe', 'contact form marketing', 'lead generation',
        'scam service', 'crypto investment', 'forex trading',
    ],

    'quote_response_time' => 'within 1 business day',

    // The Tools menu (header, side menu, footer and the tabs on the tool pages themselves).
    'tools' => [
        ['route' => 'tools.shipping-estimator', 'label' => 'Shipping Estimator', 'note' => 'Price, tax and space in one go', 'icon' => 'fa-calculator'],
        ['route' => 'tools.container-fill', 'label' => 'Container Fill Calculator', 'note' => 'See how much of a container you need', 'icon' => 'fa-boxes-stacked'],
        ['route' => 'tools.duty-estimator', 'label' => 'Duty & Tax Estimator', 'note' => 'Import taxes on your goods in Ghana', 'icon' => 'fa-file-invoice-dollar'],
        ['route' => 'tools.cbm-calculator', 'label' => 'Size & Weight Calculator', 'note' => 'Cubic metres, cubic feet and kilos', 'icon' => 'fa-ruler-combined'],
        ['route' => 'our-tracking', 'label' => 'Track a Shipment', 'note' => 'Follow a tracking number', 'icon' => 'fa-location-crosshairs'],
    ],

    // Published on the delivery policy, FAQ and quote pages; required for payment-processor compliance.
    'delivery_timeframes' => [
        [
            'service' => 'Ocean Freight',
            'estimate' => '45&ndash;60 days',
            'notes' => 'Port-to-port sailing time plus customs clearance and inland delivery.',
        ],
        [
            'service' => 'Road Freight &amp; Last-Mile Delivery',
            'estimate' => '1&ndash;3 business days',
            'notes' => 'Local and regional transport once cargo has cleared the port or left our warehouse.',
        ],
        [
            'service' => 'Ecommerce Package Forwarding',
            'estimate' => '10&ndash;21 business days',
            'notes' => 'Measured from the day your package is received at our US address, not from the date you ordered it from the retailer.',
        ],
    ],

    /*
    | The services, in the order they appear on the services page. Drives the footer,
    | the canvas menu and the homepage teaser, all linking to /our-services#{slug}.
    */
    'services' => [
        'ocean-freight' => [
            'label' => 'Ocean Freight',
            'tagline' => 'Cost-effective sea freight for bulk and oversized shipments.',
            'icon' => 'fa-ship',
            'thumb' => 'images/serv-s6.png',
        ],
        'road-freight' => [
            'label' => 'Road Freight',
            'tagline' => 'Dependable road transport and last-mile delivery for local shipments.',
            'icon' => 'fa-truck-fast',
            'thumb' => 'images/serv-s5.png',
        ],
        'warehousing' => [
            'label' => 'Warehousing',
            'tagline' => 'Secure storage and inventory support — coming soon from our group.',
            'icon' => 'fa-warehouse',
            'thumb' => 'images/serv-s9.png',
            'badge' => 'Coming Soon',
        ],
        'ecommerce-logistics' => [
            'label' => 'Ecommerce Logistics',
            'tagline' => 'Package forwarding for Amazon, eBay, Walmart and Best Buy purchases.',
            'icon' => 'fa-boxes-packing',
            'thumb' => 'images/serv-s4.png',
        ],
    ],

    /*
    | Banner behind the page title on every sub-page (and the 404 and shipment portal),
    | relative to public/site. The theme lays a 60% navy overlay over it and puts the
    | title on the left, so the subject belongs on the right.
    */
    'page_banner' => 'images/hero/page-banner.jpg',

    /*
    | Homepage hero, in slide order. `image` is relative to public/site; photos are
    | 1600px-wide JPGs in images/hero with the subjects in the right two-thirds, since
    | the copy panel covers the left of the frame.
    | `layout` is "scene" (full-bleed photo), "poster" (a portrait flyer beside the copy) or "banner"
    | (finished 2:1 artwork in `banner`, shown whole on desktop; phones get the copy over `image` instead).
    | A `cta` without a `route` goes to KASAROSE MARKET.
    */
    'hero_slides' => [
        [
            'step' => 'Pickup',
            'step_note' => 'Across the US',
            'layout' => 'scene',
            'image' => 'images/hero/pickup-usa.jpg',
            'alt' => 'A KASAROSE LOGISTICS courier in branded uniform collecting a parcel from a home in the United States',
            'eyebrow' => 'Ship from the USA to Ghana',
            'heading' => 'Their doorstep in America. <em>Your door in Ghana.</em>',
            'text' => 'Book a pickup anywhere in the US. Our uniformed crew collects, ships and hands it over in Ghana &mdash; tracked every mile.',
            'cta' => ['label' => 'Book a Pickup', 'route' => 'quote'],
        ],
        [
            'step' => 'Ship',
            'step_note' => 'By sea',
            'layout' => 'scene',
            'image' => 'images/hero/shipping-usa.jpg',
            'alt' => 'KASAROSE LOGISTICS warehouse staff scanning and loading labelled boxes at the US warehouse',
            'eyebrow' => 'Checked, scanned &amp; shipped',
            'heading' => 'Every box scanned. <em>Every mile tracked.</em>',
            'text' => 'Packed and labelled at our US warehouse, then shipped to Ghana by sea &mdash; with status updates by SMS, email and the app.',
            'cta' => ['label' => 'Get a Quote', 'route' => 'quote'],
        ],
        [
            'step' => 'Deliver',
            'step_note' => 'Anywhere in Ghana',
            'layout' => 'scene',
            'image' => 'images/hero/delivery-ghana.jpg',
            'alt' => 'A KASAROSE LOGISTICS courier in branded uniform handing a parcel to a customer at her gate in Ghana',
            'eyebrow' => 'Delivered to the door in Ghana',
            'heading' => 'Accra, Kumasi &amp; beyond. <em>Right to your door.</em>',
            'text' => 'No port queues, no chasing. Our Ghana crew brings your package to your home or business and gets a signature on handover.',
            'cta' => ['label' => 'Track a Shipment', 'route' => 'our-tracking'],
        ],
        [
            'step' => 'Doorstep',
            'step_note' => 'Signed &amp; smiling',
            'layout' => 'scene',
            'image' => 'images/hero/delivery-ghana-family.jpg',
            'alt' => 'A KASAROSE LOGISTICS courier handing a parcel to a smiling mother and daughter at their front door in Ghana',
            'eyebrow' => 'Sent with love from the USA',
            'heading' => 'Packed in America. <em>Opened with a smile in Ghana.</em>',
            'text' => 'Gifts, groceries, electronics and everything in between &mdash; carried from your family in the US to your family in Ghana.',
            'cta' => ['label' => 'Send a Package', 'route' => 'quote'],
        ],
        [
            'step' => 'Home to Home',
            'step_note' => 'Door to door',
            'layout' => 'poster',
            'image' => 'images/hero/usa-to-ghana-flyer.jpg',
            'alt' => 'KASAROSE LOGISTICS flyer: Send your packages door-to-door from USA to Ghana — from US business to Ghana business, from US home to Ghana home',
            'eyebrow' => 'Your trusted partner in Ghana shipping',
            'heading' => 'Home to home. <em>US to Ghana.</em>',
            'text' => 'We pick up from your door in the US and deliver to your family&rsquo;s door in Ghana &mdash; one call on either side of the Atlantic gets your packages moving.',
            'cta' => ['label' => 'Get a Quote', 'route' => 'quote'],
        ],
        [
            'step' => 'Business to Business',
            'step_note' => 'KASAROSE MARKET',
            'layout' => 'banner',
            'banner' => 'images/hero/kasarose-market-banner.jpg',
            'image' => 'images/hero/kasarose-market-phone.jpg',
            'alt' => 'KASAROSE MARKET, Ghana\'s online marketplace: Shop Ghana. We shop, ship and deliver to your door. Verified vendors, live auctions and nationwide delivery.',
            'eyebrow' => 'Ghana&rsquo;s online marketplace',
            'heading' => 'Shop Ghana. <em>We shop, ship and deliver to your door.</em>',
            'text' => 'Deals and live auctions from vetted Ghanaian vendors, right now.',
            'cta' => ['label' => 'Start Shopping'],
        ],
    ],

    /*
    | Feedback categories offered on the public feedback form — the back-office list
    | (CustomerFeedback::CATEGORIES) minus the mobility-only ones, which belong to Neoride.
    */
    'feedback_categories' => [
        'Delivery Speed',
        'Item Condition',
        'Late Delivery',
        'Wrong Address',
        'Damaged Item',
        'Damaged Packaging',
        'Wrong Item Sent',
        'Missing Item',
        'Ignored Instructions',
        'Other',
    ],

    /*
    | The places a shipment travels from or to, keyed by the name stored in
    | shipments.origin_branch_id / destination_branch_id. Drives the back-office
    | "Shipping From (State)" / "To" pickers, the "states we collect from" copy and the
    | scene on the tracking page's Origin / Destination cards. `image` is relative to
    | public/site (flat-vector scenes, 960x480, landmark kept clear of the edges).
    | Add a state here, not in a blade or a Filament form.
    */
    'service_states' => [
        'Michigan' => ['image' => 'images/states/michigan.svg', 'landmark' => 'Detroit &amp; the Renaissance Center'],
        'Illinois' => ['image' => 'images/states/illinois.svg', 'landmark' => 'Chicago &amp; Willis Tower'],
        'Indiana' => ['image' => 'images/states/indiana.svg', 'landmark' => 'Indianapolis &amp; the Soldiers&rsquo; and Sailors&rsquo; Monument'],
        // 'New York' => ['image' => 'images/states/new-york.svg', 'landmark' => 'New York Harbor &amp; the Statue of Liberty'],
        // 'New Jersey' => ['image' => 'images/states/new-jersey.svg', 'landmark' => 'Barnegat Lighthouse on the Jersey Shore'],
        'Pennsylvania' => ['image' => 'images/states/pennsylvania.svg', 'landmark' => 'Philadelphia &amp; Independence Hall'],
        'Kentucky' => ['image' => 'images/states/kentucky.svg', 'landmark' => 'Louisville &amp; the twin spires of Churchill Downs'],
        'Ohio' => ['image' => 'images/states/ohio.svg', 'landmark' => 'Cleveland &amp; Terminal Tower'],
        'Missouri' => ['image' => 'images/states/missouri.svg', 'landmark' => 'St. Louis &amp; the Gateway Arch'],
        // 'Texas' => ['image' => 'images/states/texas.svg', 'landmark' => 'Dallas &amp; Reunion Tower'],
        // 'Maryland' => ['image' => 'images/states/maryland.svg', 'landmark' => 'Baltimore&rsquo;s Inner Harbor'],
        // 'Maine' => ['image' => 'images/states/maine.svg', 'landmark' => 'Portland Head Light, Cape Elizabeth'],
        'Ghana' => ['image' => 'images/states/ghana.svg', 'landmark' => 'Accra &amp; the Black Star Gate'],
    ],

    /*
    | The investors page (/investors): client growth and revenue charts built from live
    | data by App\Services\PublicInvestorMetrics. Revenue is billed shipment value in USD
    | (shipments.total, cancelled shipments excluded). Set WEBSITE_INVESTOR_FIGURES=false
    | to keep the page but hide the absolute revenue figures (growth stays visible).
    */
    'investors' => [
        'show_revenue_figures' => (bool) env('WEBSITE_INVESTOR_FIGURES', true),
        'cache_minutes' => 360,
        'months' => 24,
        'contact_email' => env('WEBSITE_INVESTOR_EMAIL', 'support@kasarose.com'),
    ],

];
