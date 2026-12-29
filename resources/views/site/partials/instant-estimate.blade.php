{{-- Homepage taste of the shipping estimator; the list carries over to the full tool. --}}
@if ($estimateItems !== [])
@push('styles')
   <link rel="stylesheet" href="@siteAsset('css/ship-planner.css')">
@endpush
@push('scripts')
   <script src="@siteAsset('js/ship-planner.js')" defer></script>
@endpush
   <section class="sp sp-band" data-planner="mini" data-estimate-url="{{ route('tools.estimate') }}">
      <div class="container">
         <div class="sp-band__grid">
            <div>
               <h2 class="display-4">Get an Instant Price Estimate</h2>
               <p>Tap what you are sending. See the shipping price and import tax to Ghana right away.</p>
               <div class="sp-items sp-items--mini" data-items></div>
            </div>
            <div class="sp-card sp-card--price" aria-live="polite" data-results>
               <p class="sp-card__label">Estimated total</p>
               <p class="sp-total" data-total>$0</p>
               <dl class="sp-lines">
                  <div><dt>Sea shipping to Ghana</dt><dd data-shipping>$0</dd></div>
                  <div data-tax-row><dt>Import duty &amp; taxes</dt><dd data-tax-billed>$0</dd></div>
               </dl>
               <p class="sp-card__warn" data-unpriced hidden></p>
               <p class="sp-card__small" data-others hidden></p>
               <p class="sp-card__small" data-tax-starts hidden></p>
               <p class="sp-error" data-error role="alert" hidden></p>
               <a href="{{ route('tools.shipping-estimator') }}" class="btn btn-primary w-100">See all items &amp; full estimate <i class="fa fa-arrow-right"></i><span></span></a>
               <p class="sp-card__small mb-0">An estimate. We confirm your price in writing before pickup.</p>
            </div>
         </div>
      </div>
   </section>
   <script type="application/json" id="sp-catalogue">{!! json_encode($estimateItems, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>
@endif
