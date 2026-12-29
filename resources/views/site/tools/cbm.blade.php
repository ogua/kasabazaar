@extends('site.layouts.app')

@section('title', 'Size & Weight (CBM) Calculator')
@section('meta_description', 'Work out cubic metres (CBM), cubic feet and weight for boxes, barrels and crates in inches, feet or centimetres, pounds or kilos.')

@push('styles')
   <link rel="stylesheet" href="@siteAsset('css/ship-planner.css')">
@endpush
@push('scripts')
   <script src="@siteAsset('js/ship-planner.js')" defer></script>
@endpush

@section('content')

   @include('site.tools.banner', ['heading' => 'Size & Weight Calculator'])

   <section class="sp sec-padding">
      <div class="container">
         @include('site.tools.tabs')
         <p class="sp-intro">Measure the outside of each package. Enter the size and weight of one, then how many you have.</p>

         <div class="sp-grid" data-cbm>
            <div class="sp-main">
               <div class="sp-panel">
                  <div class="sp-panel__head">
                     <h2>Your packages</h2>
                     <div class="sp-actions">
                        <label>Size in <select class="sp-select" data-size-unit><option value="in">inches</option><option value="ft">feet</option><option value="cm">centimetres</option></select></label>
                        <label>Weight in <select class="sp-select" data-weight-unit><option value="lb">pounds</option><option value="kg">kilos</option></select></label>
                     </div>
                  </div>
                  <div data-cbm-rows></div>
                  <button type="button" class="sp-add" data-cbm-add><i class="fa-solid fa-plus" aria-hidden="true"></i> Add another package</button>
               </div>
            </div>
            <aside class="sp-side" aria-live="polite">
               <div class="sp-card sp-card--price">
                  <p class="sp-card__label">Total volume</p>
                  <p class="sp-total"><span data-cbm-m3>0</span> m&sup3;</p>
                  <dl class="sp-lines">
                     <div><dt>Cubic feet</dt><dd data-cbm-ft3>0</dd></div>
                     <div><dt>Weight</dt><dd data-cbm-weight>0 lb</dd></div>
                     <div><dt>Packages</dt><dd data-cbm-count>0</dd></div>
                  </dl>
                  <button type="button" class="btn btn-primary w-100" data-cbm-send data-url="{{ route('tools.shipping-estimator') }}">Price these packages <i class="fa fa-arrow-right"></i><span></span></button>
               </div>
            </aside>
         </div>

         <div class="sp-help">
            <div><h3>What is a CBM?</h3><p>One cubic metre: a cube one metre on every side, or 35.3 cubic feet. Carriers use it to measure how much room cargo takes.</p></div>
            <div><h3>How is it worked out?</h3><p>Length &times; width &times; height for one package, times the number of packages. A 24 &times; 24 &times; 35 inch barrel is 0.33 m&sup3;.</p></div>
            <div><h3>Barrels and odd shapes</h3><p>Measure the widest points, as if the item were in a box. That is the space it takes up in the container.</p></div>
         </div>
      </div>
   </section>

@endsection
