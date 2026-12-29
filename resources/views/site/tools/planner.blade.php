@extends('site.layouts.app')

@php
    $copy = [
        'estimator' => [
            'title' => 'Shipping Estimator: USA to Ghana',
            'description' => 'Add what you are sending from the USA to Ghana and see the shipping price, import tax, delivery time and container space straight away.',
            'heading' => 'Get an Instant Price Estimate',
            'intro' => 'Pick your items. The price, import tax and container space update as you go.',
        ],
        'container' => [
            'title' => 'Container Fill Calculator',
            'description' => 'See how much of a 20 ft, 40 ft or 40 ft high cube container your cargo fills, what limits it, and what else would fit.',
            'heading' => 'Container Fill Calculator',
            'intro' => 'Add your cargo and watch the container fill. We check space, weight, floor area and the door.',
        ],
        'duty' => [
            'title' => 'Ghana Import Duty & Tax Estimator',
            'description' => 'Estimate the import duty and taxes on goods shipped to Ghana, item by item, for household effects or commercial goods.',
            'heading' => 'Duty & Tax Estimator',
            'intro' => 'Add your items and what they are worth to see the import duty and taxes to expect.',
        ],
    ][$tool];
    $cards = ['estimator' => ['price', 'tax', 'space'], 'container' => ['space', 'price', 'tax'], 'duty' => ['tax', 'price', 'space']][$tool];
    $ocean = collect($deliveryTimeframes)->firstWhere('service', 'Ocean Freight');
    $rates = \App\Services\Billing\BillingSettings::taxRates();
@endphp

@section('title', $copy['title'])
@section('meta_description', $copy['description'])

@push('styles')
   <link rel="stylesheet" href="@siteAsset('css/ship-planner.css')">
@endpush
@push('scripts')
   <script src="@siteAsset('js/ship-planner.js')" defer></script>
@endpush

@section('content')

   @include('site.tools.banner', ['heading' => $copy['heading']])

   <section class="sp sec-padding" data-planner="{{ $tool }}" data-estimate-url="{{ route('tools.estimate') }}">
      <div class="container">
         @include('site.tools.tabs')

         <p class="sp-intro">{{ $copy['intro'] }}</p>
         <noscript><p class="sp-note">This tool needs JavaScript. You can still <a href="{{ route('quote') }}">request a quote</a> and we will price your items for you.</p></noscript>

         <div class="sp-grid">
            <div class="sp-main">

               <div class="sp-panel">
                  <div class="sp-panel__head">
                     <h2>What are you sending?</h2>
                     <label class="sp-search">
                        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                        <span class="visually-hidden">Search items</span>
                        <input type="search" data-search placeholder="Search: barrel, TV, sofa&hellip;" autocomplete="off">
                     </label>
                  </div>
                  <div class="sp-chips" data-groups role="group" aria-label="Item groups">
                     <button type="button" data-group="popular" aria-pressed="true">Most shipped</button>
                     @foreach (\App\Models\ItemType::GROUPS as $key => $label)
                     <button type="button" data-group="{{ $key }}" aria-pressed="false">{{ $label }}</button>
                     @endforeach
                  </div>
                  <div class="sp-items" data-items data-lenis-prevent></div>
                  <p class="sp-empty" data-no-match hidden>Nothing matches that. Add it as a custom item below.</p>

                  <details class="sp-custom">
                     <summary><i class="fa-solid fa-plus" aria-hidden="true"></i> Something else? Enter its size</summary>
                     <form data-custom>
                        <label class="sp-field sp-field--wide">Item
                           <input name="name" maxlength="80" placeholder="e.g. Wooden crate" required></label>
                        <label class="sp-field">Length (in) <input name="length" type="number" min="1" max="600" step="any" inputmode="decimal" required></label>
                        <label class="sp-field">Width (in) <input name="width" type="number" min="1" max="600" step="any" inputmode="decimal" required></label>
                        <label class="sp-field">Height (in) <input name="height" type="number" min="1" max="600" step="any" inputmode="decimal" required></label>
                        <label class="sp-field">Weight (lb) <input name="weight" type="number" min="0" max="60000" step="any" inputmode="decimal"></label>
                        <button type="submit" class="btn btn-primary btn-xs">Add item <span></span></button>
                     </form>
                  </details>
               </div>

               <div class="sp-panel" data-list-panel>
                  <div class="sp-panel__head">
                     <h2>Your list</h2>
                     <div class="sp-actions">
                        <button type="button" data-share><i class="fa-solid fa-link" aria-hidden="true"></i> Copy link</button>
                        <a href="#" data-whatsapp target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp" aria-hidden="true"></i> WhatsApp</a>
                        <button type="button" data-clear><i class="fa-solid fa-trash-can" aria-hidden="true"></i> Clear</button>
                     </div>
                  </div>
                  <p class="sp-empty" data-list-empty>Your list is empty. Tap an item above to add it.</p>
                  <ul class="sp-list" data-list></ul>
                  <p class="sp-note" data-list-note hidden>Goods value is what the items are worth, not the shipping price. We start with a typical figure; change it to your own.</p>
               </div>
            </div>

            <aside class="sp-side" aria-live="polite" aria-busy="false" data-results>
               <p class="sp-error" data-error role="alert" hidden></p>
               @foreach ($cards as $card)
               @if ($card === 'price')
               <div class="sp-card sp-card--price">
                  <p class="sp-card__label">Estimated total</p>
                  <p class="sp-total" data-total>$0</p>
                  <dl class="sp-lines">
                     <div><dt>Sea shipping to Ghana</dt><dd data-shipping>$0</dd></div>
                     <div data-tax-row><dt>Import duty &amp; taxes</dt><dd data-tax-billed>$0</dd></div>
                  </dl>
                  <p class="sp-card__warn" data-unpriced hidden></p>
                  <p class="sp-card__meta"><i class="fa-solid fa-ship" aria-hidden="true"></i> By sea, about {!! $ocean['estimate'] ?? '' !!}</p>
                  <p class="sp-card__small">An estimate. We confirm your price in writing before pickup.</p>
                  <a href="#sp-quote" class="btn btn-primary w-100">Send me this quote <i class="fa fa-arrow-right"></i><span></span></a>
               </div>
               @elseif ($card === 'tax')
               <div class="sp-card">
                  <h2 class="sp-card__title">Import duty &amp; taxes</h2>
                  <div class="sp-toggle" role="group" aria-label="What the goods are for">
                     <button type="button" data-treatment="personal" aria-pressed="true">Personal use</button>
                     <button type="button" data-treatment="commercial" aria-pressed="false">For sale</button>
                  </div>
                  <dl class="sp-lines" data-tax-parts></dl>
                  <p class="sp-card__small" data-tax-compare></p>
                  <p class="sp-card__warn" data-vehicle-tax hidden></p>
                  <p class="sp-card__small" data-tax-starts hidden></p>
               </div>
               @else
               <div class="sp-card" data-space-card>
                  <h2 class="sp-card__title">Space</h2>
                  <dl class="sp-lines">
                     <div><dt>Volume</dt><dd data-volume>0 cu ft</dd></div>
                     <div><dt>Weight</dt><dd data-weight>0 lb</dd></div>
                  </dl>
                  <p class="sp-advice"><strong data-advice-title>Add items to see how much space they take.</strong> <span data-advice-text></span></p>
               </div>
               @endif
               @endforeach
            </aside>
         </div>

         <div class="sp-panel sp-stage{{ $tool === 'container' ? ' sp-stage--first' : '' }}">
            <div class="sp-panel__head">
               <h2>Your container</h2>
               <div class="sp-toggle" role="group" aria-label="Container size">
                  @foreach (config('containers.types') as $key => $container)
                  <button type="button" data-container="{{ $key }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}">{{ $container['name'] }}</button>
                  @endforeach
               </div>
            </div>
            <div class="sp-stage__body">
               <div class="sp-drawing" data-drawing role="img" aria-label="Side view of an empty container"></div>
               <div class="sp-gauge">
                  <p class="sp-gauge__value"><span data-fill>0</span>% <small>full</small></p>
                  <div class="sp-meter" data-meter="space"><span>Space</span><i><b></b></i><em>0%</em></div>
                  <div class="sp-meter" data-meter="weight"><span>Weight</span><i><b></b></i><em>0%</em></div>
                  <div class="sp-meter" data-meter="floor"><span>Floor</span><i><b></b></i><em>0%</em></div>
                  <p class="sp-card__small" data-limit></p>
               </div>
            </div>
            <div class="sp-legend" data-legend></div>
            <p class="sp-card__warn" data-blocked hidden></p>
            <div class="sp-room" data-room hidden>
               <h3>Room left for any one of these</h3>
               <ul data-room-list></ul>
            </div>
            <p class="sp-card__small">Fill allows for the gaps mixed cargo always leaves ({{ (int) round(config('containers.packing_efficiency') * 100) }}% of the inside is usable). The drawing is a guide, not a loading plan.</p>
         </div>

         <div class="sp-panel" id="sp-quote">
            <div class="sp-panel__head"><h2>Send me this quote</h2></div>
            <p>We check your list and reply {!! config('website.quote_response_time') !!} with a confirmed price.</p>
            <form id="ajax-contact" method="post" action="{{ route('website.enquiries.store') }}" class="sp-quote">
               @csrf
               <input type="hidden" name="form_type" value="quote">
               @include('site.partials.form-guard')
               <input type="hidden" name="plan" value="" data-plan>
               <label class="sp-field">Your name <input type="text" name="name" autocomplete="name" maxlength="255" required></label>
               <label class="sp-field">Email <input type="email" name="email" autocomplete="email" maxlength="255" required></label>
               <label class="sp-field">Phone <input type="tel" name="phone" autocomplete="tel" maxlength="50" required></label>
               <label class="sp-field">Pickup state
                  <select name="departure" class="sp-select">
                     <option value="">Choose a state</option>
                     @foreach (array_keys(config('website.service_states')) as $state)
                     <option>{{ $state }}</option>
                     @endforeach
                     <option>Another state</option>
                  </select></label>
               <label class="sp-field">Delivery town in Ghana <input type="text" name="city_deliver" maxlength="255" placeholder="e.g. Kumasi"></label>
               <label class="sp-field sp-field--full">Anything else we should know? <textarea name="message" rows="3" maxlength="4000"></textarea></label>
               <div class="sp-field--full">@include('site.partials.sms-consent')</div>
               <div class="sp-field--full">
                  <button type="submit" class="btn btn-primary">Send my list <i class="fa fa-arrow-right"></i><span></span></button>
                  <div id="form-messages" class="mt-3"></div>
               </div>
            </form>
         </div>

         <div class="sp-help">
            @if ($tool === 'container')
            <div><h3>What fills a container first?</h3><p>Boxes and barrels usually run out of space. Rice, tiles and engines run out of weight. Fridges, televisions and cars run out of floor, because nothing heavy can go on top of them.</p></div>
            <div><h3>Shared or full container?</h3><p>Under about {{ config('containers.shared_below_percent') }}% of a 20 ft container, sharing is normally the better deal. Above that, ask us to price a full one.</p></div>
            <div><h3>Where do the sizes come from?</h3><p>From the usual outside size of each item, boxed for shipping. If yours is different, add it as a custom item.</p></div>
            @elseif ($tool === 'duty')
            <div><h3>Personal use</h3><p>Household goods for you or your family are charged at a single rate of {{ $rates['personal'] + 0 }}% of what they are worth.</p></div>
            <div><h3>Goods for sale</h3><p>Duty depends on the item. Import levies, NHIL, GETFund and VAT ({{ $rates['vat'] + 0 }}%) are then added in that order.</p></div>
            <div><h3>Vehicles</h3><p>Customs values each vehicle when it arrives, by make, year and engine. We show a guide figure; you pay the real one on clearance.</p></div>
            @else
            <div><h3>What the price covers</h3><p>Sea freight from the USA to Ghana at our usual price for each item. We confirm pickup and delivery details with your quote.</p></div>
            <div><h3>Can the price change?</h3><p>Yes, if the items or sizes differ from your list. We confirm the final figure with you before pickup.</p></div>
            <div><h3>When do I pay?</h3><p>Pay in full or in parts. The full balance is due within {{ \App\Services\Billing\BillingSettings::lateFeeDays() }} days.</p></div>
            @endif
         </div>
      </div>
   </section>

   <script type="application/json" id="sp-catalogue">{!! json_encode($catalogue, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>

@endsection
